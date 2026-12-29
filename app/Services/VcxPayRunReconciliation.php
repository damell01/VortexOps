<?php

namespace App\Services;

use App\Models\WeeklyPayoutBatch;
use App\Support\PayRunSchedules;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only reconciliation of the exact saved pay run, never a recalculation of show profit. */
final class VcxPayRunReconciliation
{
    public function forRun(WeeklyPayoutBatch $run, ?array $preview = null): ?array
    {
        $businessId = BusinessChannelNet::vcxId();
        if (!$businessId || (int) $run->business_id !== $businessId) return null;

        // Include the whole run for reconciliation, but keep unrelated channels and
        // unallocated payroll out of the Breaks + Cards amount.
        $rows = DB::table('payouts as p')
            ->leftJoin('shows as sh', 'sh.id', '=', 'p.show_id')
            ->leftJoin('whatnot_channels as c', 'c.id', '=', DB::raw('COALESCE(p.whatnot_channel_id, sh.whatnot_channel_id)'))
            ->where('p.weekly_payout_batch_id', $run->id)
            ->select('p.id', 'p.streamer_id', 'p.payout_type', 'p.marketplace_order_id', 'p.calculated_payout',
                'p.tips_included', 'p.loan_repayment_deducted', 'p.ledger_charges_deducted', 'c.name as channel')
            ->orderBy('p.id')->get();

        $empty = ['wages' => 0, 'share' => 0, 'marketplace' => 0, 'other' => 0, 'tips' => 0, 'loans' => 0, 'ledger' => 0, 'recorded' => 0];
        $groups = ['Breaks + Cards' => $empty, 'Other channels' => $empty, 'Unallocated' => $empty];
        $byChannel = [];
        $cents = fn ($amount) => (int) round((float) $amount * 100);

        // Reuse the very same draft finalization preview that the pay-run
        // workspace shows. Allocate only by its actual posting order, not by
        // the origin of a charge (personal withholding can cross channels).
        $projection = $run->status === 'draft'
            ? $this->projectedDeductions($rows, $preview ?? app(PayoutService::class)->previewFinalization($run))
            : null;
        $expectedGroups = $groups;
        $expectedChannels = [];

        foreach ($rows as $row) {
            $channel = $row->channel ?? 'Unallocated';
            $group = $row->channel === null ? 'Unallocated' : (BusinessChannelNet::isPairChannel($channel) ? 'Breaks + Cards' : 'Other channels');
            $pay = $cents($row->calculated_payout);
            $tips = $cents($row->tips_included);
            $loan = $cents($row->loan_repayment_deducted);
            $ledger = $cents($row->ledger_charges_deducted);

            // Stored payout already includes tips and is reduced by any posted
            // withholding. Reconstruct compensation once, using signed deductions.
            // Marketplace is credited to its own component, not counted in share twice.
            $category = match (true) {
                $row->marketplace_order_id !== null => 'marketplace',
                in_array($row->payout_type, PayRunSchedules::SHARE_TYPES, true) => 'share',
                in_array($row->payout_type, ['hourly', 'show_hours', 'clocked_time', 'pwe_labels', FulfillmentShipmentPayroll::TYPE], true) => 'wages',
                default => 'other',
            };
            $line = $empty;
            $line[$category] = $pay + $loan + $ledger - $tips;
            $line['tips'] = $tips;
            $line['loans'] = $loan;
            $line['ledger'] = $ledger;
            $line['recorded'] = $pay;
            $byChannel[$channel] ??= $empty;
            foreach ($line as $key => $value) {
                $groups[$group][$key] += $value;
                $byChannel[$channel][$key] += $value;
            }
            if ($projection !== null) {
                $extra = $projection[$row->id] ?? ['loan' => 0, 'ledger' => 0];
                $expected = $line;
                $expected['loans'] += $extra['loan'];
                $expected['ledger'] += $extra['ledger'];
                $expected['recorded'] -= $extra['loan'] + $extra['ledger'];
                $expectedChannels[$channel] ??= $empty;
                foreach ($expected as $key => $value) {
                    $expectedGroups[$group][$key] += $value;
                    $expectedChannels[$channel][$key] += $value;
                }
            }
        }
        $total = $empty;
        foreach ($groups as $group) {
            foreach ($group as $key => $value) $total[$key] += $value;
        }
        $money = fn (array $values) => array_map(fn ($value) => $value / 100, $values);
        $closed = in_array($run->status, ['finalized', 'submitted_to_adp', 'paid'], true);

        return [
            'groups' => array_map($money, $groups),
            'channels' => array_map($money, $byChannel),
            'total' => $money($total),
            'closed' => $closed,
            'projection' => $projection === null ? null : [
                'groups' => array_map($money, $expectedGroups),
                'channels' => array_map($money, $expectedChannels),
                'total' => array_sum(array_column($expectedGroups, 'recorded')) / 100,
            ],
            'saved_run_total' => (float) $run->total_payout,
            'matches_saved_total' => $cents($run->total_payout) === $total['recorded'],
        ];
    }

    /**
     * Reconcile the existing per-person finalization plan to the exact lines
     * that will absorb it: loan on first payout, then capped ledger deduction
     * in payout id order. Preserved correction drafts already include posted
     * deductions. If the plan and saved lines do not reconcile, report only
     * the recorded totals; never invent a channel allocation.
     *
     * @return array<int, array{loan:int,ledger:int}>|null
     */
    private function projectedDeductions(Collection $rows, array $preview): ?array
    {
        $cents = fn ($amount) => (int) round((float) $amount * 100);
        $people = $rows->groupBy('streamer_id');
        $plans = collect($preview['rows'] ?? [])->keyBy('streamer_id');
        if ($people->count() !== $plans->count()) return null;

        $extra = [];
        $projectedNet = 0;
        foreach ($people as $id => $lines) {
            $plan = $plans->get($id);
            if (!$plan) return null;

            $current = $lines->sum(fn ($line) => $cents($line->calculated_payout));
            $postedLoans = $lines->sum(fn ($line) => $cents($line->loan_repayment_deducted));
            $postedLedger = $lines->sum(fn ($line) => $cents($line->ledger_charges_deducted));
            $loan = $cents($plan['loan']);
            $ledger = $cents($plan['ledger']);
            $net = $cents($plan['net']);
            $gross = $cents($plan['gross']);

            // Already posted (or no deductions): do not subtract again.
            if ($current === $net && $postedLoans === $loan && $postedLedger === $ledger
                && $gross === $current + $postedLoans + $postedLedger) {
                $projectedNet += $net;
                continue;
            }

            if ($lines->contains(fn ($line) => $cents($line->loan_repayment_deducted) !== 0
                || $cents($line->ledger_charges_deducted) !== 0)
                || $gross !== $current || $loan < 0 || $ledger < 0
                || $current - $loan - $ledger !== $net
                || $loan > max(0, $cents($lines->first()->calculated_payout))) {
                return null;
            }

            $remaining = $ledger;
            foreach ($lines as $index => $line) {
                $lineLoan = $index === 0 ? $loan : 0;
                $lineLedger = min($remaining, max(0, $cents($line->calculated_payout) - $lineLoan));
                $extra[$line->id] = ['loan' => $lineLoan, 'ledger' => $lineLedger];
                $remaining -= $lineLedger;
            }
            if ($remaining !== 0) return null;
            $projectedNet += $net;
        }
        return $projectedNet === $cents($preview['net']) ? $extra : null;
    }
}
