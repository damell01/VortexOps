<?php

namespace App\Support;

use App\Models\Show;
use App\Models\StreamerLogEntry;
use App\Models\WeeklyPayoutBatch;

/**
 * What goes to the business's separate bank account for a pay run's shows:
 *
 *     product cost            what the stock sold on those shows cost
 *   + business revenue        Whatnot net earnings − product cost − ledger chargebacks − everything paid for them
 *   = transfer
 *
 * A show's pay can be split across runs: wages weekly, profit share monthly,
 * tips monthly. So the transfer belongs to the run that pays a show's wages
 * (or an all-pay run), and counts all of that show's pay except tips, which
 * aren't part of Whatnot's net — whichever run pays it. Profit-share and
 * Tips runs have no transfer of their own, so no show is counted twice.
 */
class BusinessTransfer
{
    /** @return array{shows:int,product_cost:float,net:float,payouts:float,business_revenue:float,transfer:float}|null */
    public static function forRun(WeeklyPayoutBatch $run): ?array
    {
        if (in_array($run->kind, ['tips', 'share'], true)) {
            return null;
        }

        $payouts = $run->relationLoaded('payouts') ? $run->payouts : $run->payouts()->get();
        $showIds = $payouts->pluck('show_id')->filter()->unique()->values();
        if ($showIds->isEmpty()) {
            return null;
        }

        $productCost = round((float) StreamerLogEntry::whereIn('show_id', $showIds)->sum('product_cost'), 2);
        $net = round((float) Show::whereIn('id', $showIds)->sum('whatnot_net'), 2);
        $compensation = \App\Models\Payout::query()
            ->whereIn('show_id', $showIds)
            ->whereNotIn('payout_type', \App\Support\PayRunSchedules::TIP_TYPES)
            ->get(['show_id','status','calculated_payout','loan_repayment_deducted','ledger_charges_deducted','tips_included']);
        $paid = round((float) $compensation
            ->sum(fn ($p) => (float)$p->calculated_payout + (float)$p->loan_repayment_deducted + (float)$p->ledger_charges_deducted - (float)$p->tips_included), 2);
        $compensationByShow = $compensation->groupBy('show_id');

        $result = self::fromTotals($showIds->count(), $productCost, $net, $paid, self::chargebacksForShows($showIds->all()));
        $shows = Show::whereIn('id', $showIds)->get();
        $reports = StreamerLogEntry::whereIn('show_id', $showIds)->get()->groupBy('show_id');
        $issues = [];
        foreach ($showIds as $id) {
            $show = $shows->firstWhere('id', $id);
            $entries = $reports->get($id, collect());
            $pay = $compensationByShow->get($id, collect());
            if ($pay->isEmpty() || $pay->contains(fn ($line) => $line->calculated_payout === null)) {
                $issues[] = "Show #{$id}: missing calculated compensation.";
            } elseif ($pay->contains(fn ($line) => ! in_array($line->status, ['approved', 'paid'], true))) {
                $issues[] = "Show #{$id}: compensation is not finalized.";
            }
            if (! $show || $show->whatnot_net === null) {
                $issues[] = "Show #{$id}: missing Whatnot net earnings.";
            }
            if ($entries->count() !== 1 || $entries->first()?->product_cost === null) {
                $issues[] = "Show #{$id}: missing or ambiguous product cost.";
            }
        }
        $result['review_issues'] = $issues;
        return $result;
    }

    /**
     * Ledger chargebacks the business carries for these shows: approved
     * shipping charges, refunds and adjustments tied to them, except an
     * Estill streamer's, which come off that streamer's own pay instead.
     * Positive = money the channel lost; a reversal reduces it.
     */
    public static function chargebacksForShows(array $showIds): float
    {
        if ($showIds === []) return 0.0;
        $estill = \App\Services\LedgerChargeReport::chargedBusinessId();
        $vcx = \App\Services\BusinessChannelNet::vcxId();

        $sum = (float) \Illuminate\Support\Facades\DB::table('ledger_attributions as a')
            ->join('whatnot_ledger_entries as le', 'le.id', '=', 'a.whatnot_ledger_entry_id')
            ->leftJoin('streamers as s', 's.id', '=', 'a.streamer_id')
            ->where('a.status', 'approved')
            ->whereIn('a.category', \App\Services\LedgerChargeReport::CATEGORIES)
            ->whereIn('a.show_id', $showIds)
            ->when($estill, fn ($q) => $q->where(fn ($q) => $q->whereNull('s.business_id')->orWhere('s.business_id', '!=', $estill)))
            // Only VCX's verified primary-host shows get the new individual
            // and historical posting policy; other business calculations are unchanged.
            ->when($vcx, fn ($q) => $q->where(fn ($scope) => $scope
                ->whereNotExists(fn ($ownership) => $ownership->selectRaw('1')
                    ->from('show_streamer as host')
                    ->join('streamers as owner', 'owner.id', '=', 'host.streamer_id')
                    ->whereColumn('host.show_id', 'a.show_id')
                    ->where('host.is_primary', true)
                    ->where('owner.business_id', $vcx))
                ->orWhere(fn ($vcxOnly) => \App\Services\VcxBusinessLedgerCorrections::excludePersonalAndMarketplace($vcxOnly))))
            ->sum('le.amount');

        return round(-$sum, 2);
    }

    /**
     * The transfer for shows whose totals are already known — a pay run's,
     * or the Payroll Simulator's what-if figures. $payouts excludes tips.
     *
     * @return array{shows:int,product_cost:float,net:float,payouts:float,business_revenue:float,transfer:float}
     */
    public static function fromTotals(int $shows, float $productCost, float $net, float $payouts, float $chargebacks = 0.0): array
    {
        $productCost = round($productCost, 2);
        $net = round($net, 2);
        $paid = round($payouts, 2);
        $chargebacks = round($chargebacks, 2);
        $revenue = round($net - $productCost - $chargebacks - $paid, 2);

        return [
            'shows' => $shows,
            'product_cost' => $productCost,
            'net' => $net,
            'chargebacks' => $chargebacks,
            'payouts' => $paid,
            'business_revenue' => $revenue,
            'transfer' => round($productCost + $revenue, 2),
        ];
    }
}
