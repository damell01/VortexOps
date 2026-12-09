<?php

namespace App\Services;

use App\Models\PayRunLedgerCharge;
use App\Models\Payout;
use App\Models\Setting;
use App\Models\WeeklyPayoutBatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ledger chargebacks in pay runs.
 *
 * An Estill Distribution streamer's approved ledger charges (shipping
 * charges, refunds, adjustments — see LedgerChargeReport) dated inside a
 * draft pay run's period flow into it on their own, one row per ledger line,
 * along with any an earlier run moved to the next run. On the draft each can
 * be edited or removed (waived, kept as a note) with a reason. Finalizing
 * withholds them, oldest first, but never more than the person's pay for the
 * run: a charge that does not fit is marked "next run" and the next draft
 * picks it up again.
 */
class PayRunLedgerChargeService
{
    /** Run kinds that carry charges: not tips-only or one-off Other Payment runs. */
    private const KINDS = [null, 'wages', 'share'];

    /**
     * A run of a saved type follows that type's "Take ledger chargebacks"
     * switch; a run without one carries them unless it is tips or one-off.
     */
    public function appliesTo(WeeklyPayoutBatch $run): bool
    {
        if ($run->pay_run_type_id && ($type = \App\Models\PayRunType::find($run->pay_run_type_id))) {
            return (bool) $type->ledger_charges;
        }

        return in_array($run->kind, self::KINDS, true);
    }

    /**
     * Bring a draft run's charges up to date: add newly approved lines for the
     * people on it, and drop untouched lines that no longer qualify. Rows a
     * person edited or removed are left exactly as they are.
     */
    public function sync(WeeklyPayoutBatch $run): void
    {
        if ($run->status !== 'draft' || ! $this->appliesTo($run)) return;

        $business = LedgerChargeReport::chargedBusinessId();
        $streamerIds = $run->payouts()->whereHas('streamer', fn ($q) => $q->where(fn ($policy) => $policy->where('ledger_charge_policy', 'deduct')->orWhere(fn ($default) => $default->where('ledger_charge_policy', 'default')->where('business_id', $business ?? -1))))
            ->distinct()->pluck('streamer_id')->all();

        $handledElsewhere = PayRunLedgerCharge::query()
            ->where('weekly_payout_batch_id', '!=', $run->id)
            ->where(fn ($q) => $q->whereIn('status', ['deducted', 'removed'])
                ->orWhere(fn ($q) => $q->where('status', 'pending')
                    ->whereHas('batch', fn ($b) => $b->where('status', 'draft'))))
            ->select('whatnot_ledger_entry_id');

        $candidates = $streamerIds === [] ? collect() : DB::table('whatnot_ledger_entries as le')
            ->join('ledger_attributions as a', fn ($j) => $j->on('a.whatnot_ledger_entry_id', '=', 'le.id')->where('a.status', '=', 'approved'))
            ->whereIn('a.category', LedgerChargeReport::CATEGORIES)
            ->whereIn('a.streamer_id', $streamerIds)
            // This run's own pay period, plus anything an earlier run could not fit.
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('le.created_date', '>=', Carbon::parse($run->week_start)->startOfDay())
                    ->where('le.created_date', '<', Carbon::parse($run->week_end)->startOfDay()->addDay()))
                ->orWhereIn('le.id', PayRunLedgerCharge::query()->where('status', 'carried')
                    ->where('weekly_payout_batch_id', '!=', $run->id)->select('whatnot_ledger_entry_id')))
            ->whereNotIn('le.id', $handledElsewhere)
            ->get(['le.id', 'le.amount', 'a.streamer_id', 'a.show_id', 'a.category'])
            ->keyBy('id');

        DB::transaction(function () use ($run, $candidates) {
            $existing = PayRunLedgerCharge::query()->where('weekly_payout_batch_id', $run->id)->get()->keyBy('whatnot_ledger_entry_id');

            foreach ($existing as $entryId => $row) {
                if ($row->status === 'pending' && ! $row->edited && ! $candidates->has($entryId)) $row->delete();
            }

            foreach ($candidates as $entryId => $line) {
                if ($existing->has($entryId)) {
                    $row = $existing[$entryId];
                    if (! $row->edited && $row->status === 'pending') {
                        $row->fill(['streamer_id' => $line->streamer_id, 'show_id' => $line->show_id, 'category' => $line->category,
                            'ledger_amount' => $line->amount, 'amount' => round(-(float) $line->amount, 2)])->save();
                    }
                    continue;
                }
                PayRunLedgerCharge::create([
                    'weekly_payout_batch_id' => $run->id,
                    'streamer_id' => $line->streamer_id,
                    'whatnot_ledger_entry_id' => $entryId,
                    'show_id' => $line->show_id,
                    'category' => $line->category,
                    'ledger_amount' => $line->amount,
                    'amount' => round(-(float) $line->amount, 2),
                    'status' => 'pending',
                ]);
            }
        });
    }

    /** A run's charge rows, oldest ledger line first, with what the cards need. */
    public function rows(WeeklyPayoutBatch $run): Collection
    {
        return PayRunLedgerCharge::query()->where('weekly_payout_batch_id', $run->id)
            ->with(['ledgerEntry:id,created_date,transaction_type,message,whatnot_order_id,amount', 'show:id,title,show_date', 'updater:id,name'])
            ->get()
            ->sortBy(fn ($row) => [$row->ledgerEntry?->created_date?->timestamp ?? 0, $row->id])
            ->values();
    }

    /**
     * Which pending charges fit each person's pay. $available is what each
     * person has left after loans (streamer_id => amount). Credits (a charge
     * Whatnot reversed) go first, then charges oldest first; a charge that
     * would take pay below zero is left for the next run, whole.
     *
     * @return array<int, array{total: float, applied: list<int>, carried: list<int>}>
     */
    public function plan(Collection $rows, array $available): array
    {
        $plan = [];
        $profiles = \App\Models\Streamer::whereIn('id', $rows->pluck('streamer_id')->unique())->get()->keyBy('id');
        foreach ($rows->where('status', 'pending')->groupBy('streamer_id') as $streamerId => $mine) {
            if (! LedgerChargeReport::isCharged($profiles->get($streamerId))) continue;
            $left = max(0.0, (float) ($available[$streamerId] ?? 0));
            $total = 0.0;
            $applied = $carried = [];
            $ordered = $mine->sortBy(fn ($row) => [(float) $row->amount < 0 ? 0 : 1, $row->ledgerEntry?->created_date?->timestamp ?? 0, $row->id]);
            foreach ($ordered as $row) {
                $amount = round((float) $row->amount, 2);
                if ($amount <= $left + 0.004) {
                    $left = round($left - $amount, 2);
                    $total = round($total + $amount, 2);
                    $applied[] = $row->id;
                } else {
                    $carried[] = $row->id;
                }
            }
            $plan[(int) $streamerId] = ['total' => max(0.0, $total), 'applied' => $applied, 'carried' => $carried];
        }

        return $plan;
    }

    /**
     * Withhold the charges at finalization. Runs after loan repayments, on
     * the payouts as they then stand, inside finalizeBatch's transaction.
     */
    public function apply(WeeklyPayoutBatch $run): void
    {
        if (! $this->appliesTo($run)) return;
        $rows = $this->rows($run);
        if ($rows->isEmpty()) return;

        $payouts = $run->payouts()->orderBy('id')->get()->groupBy('streamer_id');
        $available = $payouts->map(fn ($lines) => (float) $lines->sum('calculated_payout'))->all();
        $plan = $this->plan($rows, $available);

        foreach ($plan as $streamerId => $entry) {
            PayRunLedgerCharge::whereIn('id', $entry['carried'])->update(['status' => 'carried']);
            foreach ($rows->whereIn('id', $entry['applied']) as $row) {
                $row->update(['status' => 'deducted', 'deducted_amount' => $row->amount]);
            }

            $remaining = $entry['total'];
            foreach ($payouts->get($streamerId, collect()) as $payout) {
                if ($remaining <= 0) break;
                $take = round(min($remaining, max(0, (float) $payout->calculated_payout)), 2);
                if ($take <= 0) continue;
                $payout->update([
                    'calculated_payout' => round((float) $payout->calculated_payout - $take, 2),
                    'ledger_charges_deducted' => round((float) $payout->ledger_charges_deducted + $take, 2),
                    'calculation_notes' => trim($payout->calculation_notes.' − $'.number_format($take, 2).' ledger chargebacks'),
                ]);
                $remaining = round($remaining - $take, 2);
            }
        }
    }

    public function edit(PayRunLedgerCharge $row, mixed $amount, string $reason): void
    {
        $this->change($row, function (PayRunLedgerCharge $row) use ($amount) {
            if (! is_numeric($amount) || round((float) $amount, 2) != (float) $amount || abs((float) $amount) > 100000) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount with at most two decimal places.']);
            }
            $row->fill(['amount' => round((float) $amount, 2), 'status' => 'pending']);
        }, $reason, 'Ledger chargeback edited');
    }

    public function remove(PayRunLedgerCharge $row, string $reason): void
    {
        $this->change($row, fn (PayRunLedgerCharge $row) => $row->fill(['status' => 'removed']), $reason, 'Ledger chargeback removed');
    }

    public function restore(PayRunLedgerCharge $row): void
    {
        $this->change($row, fn (PayRunLedgerCharge $row) => $row->fill(['status' => 'pending', 'amount' => round(-(float) $row->ledger_amount, 2), 'edited' => false]),
            'Restored to the ledger amount', 'Ledger chargeback restored', markEdited: false);
    }

    private function change(PayRunLedgerCharge $row, callable $apply, string $reason, string $log, bool $markEdited = true): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Enter a reason of up to 500 characters.']);
        }

        DB::transaction(function () use ($row, $apply, $reason, $log, $markEdited) {
            $run = WeeklyPayoutBatch::query()->lockForUpdate()->findOrFail($row->weekly_payout_batch_id);
            abort_unless($run->status === 'draft', 403, 'Only a draft pay run can change its chargebacks.');
            $row = PayRunLedgerCharge::query()->lockForUpdate()->findOrFail($row->id);
            $before = $row->only(['amount', 'status']);
            $apply($row);
            $row->fill(['reason' => $reason, 'updated_by' => auth()->id()]);
            if ($markEdited) $row->edited = true;
            $row->save();

            activity('pay_run')->causedBy(auth()->user())->performedOn($run)
                ->withProperties(['ledger_charge_id' => $row->id, 'streamer_id' => $row->streamer_id, 'before' => $before,
                    'after' => $row->only(['amount', 'status']), 'reason' => $reason])
                ->log($log);
        });
    }
}
