<?php

namespace App\Services;

use App\Models\Show;
use Illuminate\Support\Facades\DB;

/**
 * Read-only reconciliation, scoped by the worker's business and the show's
 * channel. Ledger totals are evidence to reconcile, never additions to pay.
 */
final class CrossChannelPayoutReport
{
    public function between(int $businessId, array $channelIds, string $from, string $until): array
    {
        if ($businessId <= 0 || $channelIds === [] || $from > $until) {
            throw new \InvalidArgumentException('Choose a business, at least one channel, and a valid period.');
        }

        $showIds = Show::query()->select('shows.id')->inPayrollPeriod($from, $until)
            ->whereIn('shows.whatnot_channel_id', $channelIds);

        // Prefer the run's business stamp for paid history. Older all-business
        // runs and independent payouts fall back to the worker's profile.
        $payouts = DB::table('payouts as p')
            ->join('streamers as s', 's.id', '=', 'p.streamer_id')
            ->join('shows as sh', 'sh.id', '=', 'p.show_id')
            ->leftJoin('weekly_payout_batches as b', 'b.id', '=', 'p.weekly_payout_batch_id')
            ->whereIn('p.show_id', $showIds)
            ->whereIn('p.status', ['paid', 'approved', 'draft'])
            ->where('s.member_type', 'streamer')
            ->where(fn ($q) => $q->where('b.business_id', $businessId)
                ->orWhere(fn ($fallback) => $fallback->whereNull('b.business_id')->where('s.business_id', $businessId)))
            ->groupBy('s.id', 's.name', 'sh.whatnot_channel_id')
            ->get([DB::raw('s.id as streamer_id'), DB::raw('s.name as streamer'), DB::raw('sh.whatnot_channel_id as channel_id'),
                DB::raw("SUM(CASE WHEN p.status = 'paid' THEN p.calculated_payout ELSE 0 END) as net_paid"),
                DB::raw("SUM(CASE WHEN p.status = 'paid' THEN p.tips_included ELSE 0 END) as tips_in_paid_lines"),
                DB::raw("SUM(CASE WHEN p.status = 'paid' THEN p.ledger_charges_deducted ELSE 0 END) as deductions_in_paid_lines"),
                DB::raw("SUM(CASE WHEN p.status <> 'paid' THEN p.tips_included ELSE 0 END) as tips_in_unpaid_lines")]);

        // Do not infer a streamer from the show roster or allocate an amount
        // to a business that the approved attribution explicitly contradicts.
        $ledger = DB::table('ledger_attributions as a')
            ->join('whatnot_ledger_entries as le', 'le.id', '=', 'a.whatnot_ledger_entry_id')
            ->join('streamers as s', 's.id', '=', 'a.streamer_id')
            ->join('shows as sh', 'sh.id', '=', 'a.show_id')
            ->whereIn('a.show_id', clone $showIds)
            ->whereColumn('le.whatnot_channel_id', 'sh.whatnot_channel_id')
            ->where('a.status', 'approved')
            ->whereNotNull('le.completed_date')
            ->where('s.member_type', 'streamer')
            ->where(fn ($q) => $q->where('a.business_id', $businessId)
                ->orWhere(fn ($fallback) => $fallback->whereNull('a.business_id')->where('s.business_id', $businessId)))
            ->whereIn('a.category', ['tips', ...LedgerChargeReport::CATEGORIES])
            ->groupBy('s.id', 's.name', 'sh.whatnot_channel_id', 'a.category')
            ->get([DB::raw('s.id as streamer_id'), DB::raw('s.name as streamer'), DB::raw('sh.whatnot_channel_id as channel_id'),
                'a.category', DB::raw('SUM(le.amount) as amount')]);

        $empty = [
            'net_paid_cents' => 0, 'tips_in_paid_lines_cents' => 0, 'deductions_in_paid_lines_cents' => 0,
            'tips_in_unpaid_lines_cents' => 0,
            'approved_ledger_tips_cents' => 0, 'approved_ledger_corrections_cents' => 0,
        ];
        $rows = [];
        $key = fn ($line) => $line->streamer_id.':'.$line->channel_id;
        $new = fn ($line) => [
            'streamer_id' => (int) $line->streamer_id, 'streamer' => $line->streamer, 'channel_id' => (int) $line->channel_id,
        ] + $empty;
        $cents = fn ($value) => (int) round((float) $value * 100);
        foreach ($payouts as $line) {
            $rows[$key($line)] = $new($line);
            foreach (['net_paid', 'tips_in_paid_lines', 'deductions_in_paid_lines', 'tips_in_unpaid_lines'] as $field) {
                $rows[$key($line)][$field.'_cents'] = $cents($line->{$field});
            }
        }
        foreach ($ledger as $line) {
            $id = $key($line);
            $rows[$id] ??= $new($line);
            $field = $line->category === 'tips' ? 'approved_ledger_tips_cents' : 'approved_ledger_corrections_cents';
            $rows[$id][$field] += $cents($line->amount);
        }
        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => [$a['channel_id'], $a['streamer'], $a['streamer_id']] <=> [$b['channel_id'], $b['streamer'], $b['streamer_id']]);
        $totals = $empty;
        foreach ($rows as $row) {
            foreach (array_keys($totals) as $field) {
                $totals[$field] += $row[$field];
            }
        }

        return ['rows' => $rows, 'totals' => $totals];
    }
}
