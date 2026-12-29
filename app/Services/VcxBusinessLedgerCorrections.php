<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;

/** Separate VCX channel losses from payroll postings and already-matched marketplace sales. */
final class VcxBusinessLedgerCorrections
{
    /**
     * Filter a query whose ledger aliases are a (approved attribution) and le.
     * Scope only VCX show rows at the caller; other businesses keep their rules.
     */
    public static function excludePersonalAndMarketplace(Builder $query): Builder
    {
        $chargedBusiness = LedgerChargeReport::chargedBusinessId();

        return $query
            // Current streamer-specific deduction policy wins over channel default.
            ->whereNotExists(function (Builder $personal) use ($chargedBusiness) {
                $personal->selectRaw('1')->from('streamers as personal')
                    ->whereColumn('personal.id', 'a.streamer_id')
                    ->where(function (Builder $policy) use ($chargedBusiness) {
                        $policy->where('personal.ledger_charge_policy', 'deduct');
                        if ($chargedBusiness !== null) {
                            $policy->orWhere(fn (Builder $default) => $default
                                ->where('personal.business_id', $chargedBusiness)
                                ->where(fn (Builder $mode) => $mode->whereNull('personal.ledger_charge_policy')
                                    ->orWhere('personal.ledger_charge_policy', 'default')));
                        }
                    });
            })
            // A closed personal posting/waiver is historical evidence; a subsequent
            // policy change or reassignment must not count it again as channel loss.
            ->whereNotExists(fn (Builder $history) => $history->selectRaw('1')
                ->from('pay_run_ledger_charges as personal_charge')
                ->join('weekly_payout_batches as personal_run', 'personal_run.id', '=', 'personal_charge.weekly_payout_batch_id')
                ->whereColumn('personal_charge.whatnot_ledger_entry_id', 'le.id')
                ->whereIn('personal_charge.status', ['deducted', 'removed'])
                ->whereIn('personal_run.status', ['finalized', 'submitted_to_adp', 'paid']))
            // Standalone marketplace payout includes its matched order's ledger
            // corrections in the earnings basis. If an attribution was created
            // later, this conflict requires review, not a second channel debit.
            ->whereNotExists(self::recordedMarketplace(...));
    }

    /** Input query uses the same ledger aliases; does not mutate rows. */
    public static function marketplaceConflicts(Builder $query): Builder
    {
        return $query->whereExists(self::recordedMarketplace(...));
    }

    private static function recordedMarketplace(Builder $marketplace): Builder
    {
        return $marketplace->selectRaw('1')
            ->from('marketplace_orders as market')
            ->join('payouts as market_pay', 'market_pay.marketplace_order_id', '=', 'market.id')
            ->whereColumn('market.whatnot_channel_id', 'le.whatnot_channel_id')
            ->whereColumn('market.whatnot_order_id', 'le.whatnot_order_id')
            ->where('market_pay.marketplace_component', 'sale');
    }

    /** Stored chargeback convention: positive charge, negative reversal. Display its effect on net. */
    public static function signedImpact(float $charge): string
    {
        return ($charge > 0 ? '−' : ($charge < 0 ? '+' : '')) . '$' . number_format(abs($charge), 2);
    }
}
