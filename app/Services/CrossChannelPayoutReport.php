<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Read-only recorded payout lines, grouped by originating channel and pay run. */
final class CrossChannelPayoutReport
{
    public function forCollects(string $from, string $until, string $status): array
    {
        $businessId = BusinessChannelNet::vcxId();
        if ($businessId === null) {
            return [];
        }

        return $this->between($from, $until, $businessId, includeLegacyBusiness: true, status: $status);
    }

    public function between(
        string $from,
        string $until,
        ?int $businessId = null,
        ?int $streamerId = null,
        bool $includeLegacyBusiness = false,
        string $status = 'all',
    ): array {
        $rows = DB::table('payouts as p')
            ->join('weekly_payout_batches as b', 'b.id', '=', 'p.weekly_payout_batch_id')
            ->join('streamers as s', 's.id', '=', 'p.streamer_id')
            ->leftJoin('shows as sh', 'sh.id', '=', 'p.show_id')
            ->leftJoin('whatnot_channels as c', 'c.id', '=', DB::raw('COALESCE(p.whatnot_channel_id, sh.whatnot_channel_id)'))
            ->where('b.week_start', '>=', $from)
            ->where('b.week_end', '<', Carbon::parse($until)->addDay()->toDateString())
            ->when($businessId !== null, fn ($q) => $q->where(fn ($business) => $business
                ->where('b.business_id', $businessId)
                ->when($includeLegacyBusiness, fn ($scope) => $scope->orWhere(fn ($legacy) => $legacy
                    ->whereNull('b.business_id')->where('s.business_id', $businessId)))))
            ->when($status === 'closed', fn ($q) => $q->whereIn('b.status', ['finalized', 'submitted_to_adp', 'paid']))
            ->when(! in_array($status, ['closed', 'all'], true), fn ($q) => $q->where('b.status', $status))
            ->when($streamerId !== null, fn ($q) => $q->where('p.streamer_id', $streamerId))
            ->selectRaw('b.id as run_id, b.business_id, b.week_start, b.week_end, b.status as run_status, p.streamer_id, s.name as streamer, c.id as channel_id, c.name as channel, p.payout_type, SUM(p.calculated_payout) as recorded_payout, SUM(COALESCE(p.tips_included, 0)) as included_tips, SUM(COALESCE(p.loan_repayment_deducted, 0)) as recorded_loan_deductions, SUM(COALESCE(p.ledger_charges_deducted, 0)) as recorded_ledger_deductions, COUNT(*) as payout_line_count')
            ->groupBy('b.id', 'b.business_id', 'b.week_start', 'b.week_end', 'b.status', 'p.streamer_id', 's.name', 'c.id', 'c.name', 'p.payout_type')
            ->orderBy('b.id')->orderBy('s.name')->orderBy('c.name')->orderBy('p.payout_type')->get();

        return $rows->map(fn ($row) => [
            'run_id' => (int) $row->run_id,
            'business_id' => $row->business_id,
            'week_start' => substr($row->week_start, 0, 10),
            'week_end' => substr($row->week_end, 0, 10),
            'run_status' => $row->run_status,
            'streamer_id' => (int) $row->streamer_id,
            'streamer' => $row->streamer,
            'channel_id' => $row->channel_id,
            'channel' => $row->channel ?? 'Unallocated',
            'payout_type' => $row->payout_type,
            'recorded_payout' => round((float) $row->recorded_payout, 2),
            'included_tips' => round((float) $row->included_tips, 2),
            'recorded_loan_deductions' => round((float) $row->recorded_loan_deductions, 2),
            'recorded_ledger_deductions' => round((float) $row->recorded_ledger_deductions, 2),
            'lines' => (int) $row->payout_line_count,
        ])->all();
    }
}
