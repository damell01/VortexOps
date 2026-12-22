<?php

namespace App\Services;

use App\Models\Business;
use App\Models\WhatnotChannel;
use App\Models\WhatnotLedgerEntry;
use App\Support\PaySchedule;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Read-only imported tips. Never allocates tips or changes payroll. */
class LedgerTipReport
{
    public function between(string $from, string $until, string $channel = 'all', string $business = 'all', bool $channelContext = true): array
    {
        // Only approved ledger attribution establishes financial ownership.
        $query = WhatnotLedgerEntry::query()
            ->when($channelContext, fn ($q) => $q->inChannelContext())
            ->leftJoin('ledger_attributions as attribution', function (JoinClause $join) {
                $join->on('attribution.whatnot_ledger_entry_id', '=', 'whatnot_ledger_entries.id')
                    ->where('attribution.status', '=', 'approved');
            })
            ->whereRaw('LOWER(TRIM(whatnot_ledger_entries.transaction_type)) IN (?, ?)', ['tip', 'tips'])
            ->leftJoin('shows as tip_show', 'tip_show.id', '=', 'attribution.show_id')
            // Half-open by day, so a show date stored with a time still counts.
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('tip_show.show_date', '>=', $from)
                    ->where('tip_show.show_date', '<', Carbon::parse($until)->addDay()->toDateString()))
                ->orWhere(fn ($q) => $q->whereNull('tip_show.show_date')
                    ->where('whatnot_ledger_entries.created_date', '>=', Carbon::parse($from, 'America/Chicago')->startOfDay()->utc())
                    ->where('whatnot_ledger_entries.created_date', '<', Carbon::parse($until, 'America/Chicago')->startOfDay()->addDay()->utc())))
            ->when($channel === 'unassigned', fn ($q) => $q->whereNull('whatnot_ledger_entries.whatnot_channel_id'))
            ->when(ctype_digit($channel), fn ($q) => $q->where('whatnot_ledger_entries.whatnot_channel_id', (int) $channel));

        // Group by local calendar day in PHP so DST and SQLite/MySQL agree.
        $daily = [];
        foreach ($query->toBase()->select('tip_show.show_date as payroll_day', 'whatnot_ledger_entries.created_date', 'whatnot_ledger_entries.whatnot_channel_id as channel_id', 'attribution.business_id', 'whatnot_ledger_entries.amount', 'whatnot_ledger_entries.status')->orderBy('whatnot_ledger_entries.created_date')->cursor() as $entry) {
            $day = $entry->payroll_day ? Carbon::parse($entry->payroll_day)->toDateString() : Carbon::parse($entry->created_date, 'UTC')->setTimezone('America/Chicago')->toDateString();
            $key = $day.':'.($entry->channel_id ?? 'unassigned').':'.($entry->business_id ?? 'unassigned');
            $daily[$key] ??= (object) ['day' => $day, 'channel_id' => $entry->channel_id, 'business_id' => $entry->business_id, 'credits' => 0, 'debits' => 0, 'entries' => 0, 'missing_amounts' => 0, 'pending' => 0];
            $row = $daily[$key];
            $row->credits += max(0, (float) $entry->amount);
            $row->debits += max(0, -(float) $entry->amount);
            $row->entries++;
            $row->missing_amounts += (int) ($entry->amount === null);
            $row->pending += (int) in_array(strtolower(trim((string) $entry->status)), ['pending', 'processing'], true);
        }

        $channels = WhatnotChannel::query()->pluck('name', 'id');
        $businesses = Business::query()->pluck('name', 'id');
        $rows = $weeks = $days = $unassigned = [];
        $total = $this->emptyTotals();
        $unassignedTotal = $this->emptyTotals();
        foreach ($daily as $day) {
            $unknown = $day->business_id === null;
            $matches = $business === 'all' || ($business === 'unassigned' && $unknown)
                || (ctype_digit($business) && (int) $day->business_id === (int) $business);
            $key = ($day->channel_id ?? 'unassigned').':'.($day->business_id ?? 'unassigned');
            $labels = [
                'channel' => $channels[$day->channel_id] ?? 'Unassigned channel',
                'business' => $businesses[$day->business_id] ?? 'Unassigned business',
            ];
            if (! $matches) {
                // Unknown business tips stay visible beside a business filter,
                // separately from its attributed total, so they cannot be lost
                // or mistaken for that business's payable amount.
                if ($unknown && ctype_digit($business)) {
                    $unassigned[$key] ??= $labels + $this->emptyTotals();
                    $this->add($unassigned[$key], $day);
                    $this->add($unassignedTotal, $day);
                }

                continue;
            }
            $rows[$key] ??= $labels + $this->emptyTotals();
            $this->add($rows[$key], $day);
            $this->add($total, $day);
            $days[$day->day] ??= ['day' => $day->day] + $this->emptyTotals();
            $this->add($days[$day->day], $day);
            $week = Carbon::parse($day->day)->startOfWeek(PaySchedule::startDay())->toDateString();
            $weekKey = $week.':'.$key;
            $weeks[$weekKey] ??= ['week' => $week] + $labels + $this->emptyTotals();
            $this->add($weeks[$weekKey], $day);
        }

        return ['rows' => array_values($rows), 'weeks' => array_values($weeks), 'days' => array_values($days), 'total' => $total,
            'unassigned' => array_values($unassigned), 'unassigned_total' => $unassignedTotal];
    }

    /**
     * Read-only verified tip totals for shows with exactly one assigned streamer.
     * Shared shows, duplicate order matches and missing streamer links remain
     * unattributed; never distribute their amounts automatically.
     */
    public function byStreamer(string $from, string $until, string $channel = 'all', string $business = 'all', bool $channelContext = true): array
    {
        return WhatnotLedgerEntry::query()
            ->when($channelContext, fn ($q) => $q->inChannelContext())
            ->join('ledger_attributions as attribution', function (JoinClause $join) {
                $join->on('attribution.whatnot_ledger_entry_id', '=', 'whatnot_ledger_entries.id')
                    ->where('attribution.status', '=', 'approved');
            })
            ->join('streamers', 'streamers.id', '=', 'attribution.streamer_id')
            ->when(ctype_digit($business), fn ($q) => $q->where('attribution.business_id', (int) $business))
            ->whereRaw('LOWER(TRIM(whatnot_ledger_entries.transaction_type)) IN (?, ?)', ['tip', 'tips'])
            ->leftJoin('shows as tip_show', 'tip_show.id', '=', 'attribution.show_id')
            // Half-open by day, so a show date stored with a time still counts.
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('tip_show.show_date', '>=', $from)
                    ->where('tip_show.show_date', '<', Carbon::parse($until)->addDay()->toDateString()))
                ->orWhere(fn ($q) => $q->whereNull('tip_show.show_date')
                    ->where('whatnot_ledger_entries.created_date', '>=', Carbon::parse($from, 'America/Chicago')->startOfDay()->utc())
                    ->where('whatnot_ledger_entries.created_date', '<', Carbon::parse($until, 'America/Chicago')->startOfDay()->addDay()->utc())))
            ->when(ctype_digit($channel), fn ($q) => $q->where('whatnot_ledger_entries.whatnot_channel_id', (int) $channel))
            ->when($channel === 'unassigned', fn ($q) => $q->whereNull('whatnot_ledger_entries.whatnot_channel_id'))
            ->selectRaw('streamers.id as streamer_id, streamers.name as streamer_name, streamers.business_id, COUNT(*) as entries')
            ->selectRaw('SUM(CASE WHEN whatnot_ledger_entries.amount > 0 THEN whatnot_ledger_entries.amount ELSE 0 END) as credits')
            ->selectRaw('SUM(CASE WHEN whatnot_ledger_entries.amount < 0 THEN -whatnot_ledger_entries.amount ELSE 0 END) as debits')
            ->groupBy('streamers.id', 'streamers.name', 'streamers.business_id')
            ->orderBy('streamers.name')
            ->get()
            ->map(fn ($row) => [
                'streamer_id' => (int) $row->streamer_id,
                'streamer' => $row->streamer_name,
                'business_id' => $row->business_id,
                'entries' => (int) $row->entries,
                'credits' => (int) round((float) $row->credits * 100),
                'debits' => (int) round((float) $row->debits * 100),
                'net' => (int) round(((float) $row->credits - (float) $row->debits) * 100),
            ])->all();
    }

    private function emptyTotals(): array
    {
        return ['credits' => 0, 'debits' => 0, 'net' => 0, 'entries' => 0, 'pending' => 0, 'missing_amounts' => 0];
    }

    private function add(array &$totals, object $day): void
    {
        // Accumulate integer cents, including negative corrections.
        $totals['credits'] += (int) round((float) $day->credits * 100);
        $totals['debits'] += (int) round((float) $day->debits * 100);
        $totals['net'] = $totals['credits'] - $totals['debits'];
        foreach (['entries', 'pending', 'missing_amounts'] as $field) {
            $totals[$field] += (int) $day->{$field};
        }
    }
}
