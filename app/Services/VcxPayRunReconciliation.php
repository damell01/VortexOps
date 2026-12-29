<?php

namespace App\Services;

use App\Models\WeeklyPayoutBatch;
use App\Support\PayRunSchedules;
use Illuminate\Support\Facades\DB;

/** Read-only reconciliation of the exact saved pay run, never a recalculation of show profit. */
final class VcxPayRunReconciliation
{
    public function forRun(WeeklyPayoutBatch $run): ?array
    {
        $businessId = BusinessChannelNet::vcxId();
        if (!$businessId || (int) $run->business_id !== $businessId) return null;

        // Include the whole run for reconciliation, but keep unrelated channels and
        // unallocated payroll out of the Breaks + Cards amount.
        $rows = DB::table('payouts as p')
            ->leftJoin('shows as sh', 'sh.id', '=', 'p.show_id')
            ->leftJoin('whatnot_channels as c', 'c.id', '=', DB::raw('COALESCE(p.whatnot_channel_id, sh.whatnot_channel_id)'))
            ->where('p.weekly_payout_batch_id', $run->id)
            ->select('p.payout_type', 'p.marketplace_order_id', 'p.calculated_payout',
                'p.tips_included', 'p.loan_repayment_deducted', 'p.ledger_charges_deducted', 'c.name as channel')
            ->orderBy('p.id')->get();

        $empty = ['wages' => 0, 'share' => 0, 'marketplace' => 0, 'other' => 0, 'tips' => 0, 'loans' => 0, 'ledger' => 0, 'recorded' => 0];
        $groups = ['Breaks + Cards' => $empty, 'Other channels' => $empty, 'Unallocated' => $empty];
        $byChannel = [];
        $cents = fn ($amount) => (int) round((float) $amount * 100);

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
            'saved_run_total' => (float) $run->total_payout,
            'matches_saved_total' => $cents($run->total_payout) === $total['recorded'],
        ];
    }
}
