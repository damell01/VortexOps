<?php

namespace App\Console\Commands;

use App\Models\Show;
use App\Models\ShowIngestionLog;
use App\Models\WhatnotChannel;
use Carbon\Carbon;
use Illuminate\Console\Command;

class AuditWhatnotReporting extends Command
{
    protected $signature = 'whatnot:reporting-audit
        {--since=2026-07-01 : Reporting start date}
        {--channel= : Optional channel name, username, or ID}
        {--missing-only : Only print shows with missing reporting data}
        {--limit=200 : Maximum detail rows to print}';

    protected $description = 'Audit Whatnot reporting coverage, totals, source freshness, and shows missing analytics or shipment data';

    public function handle(): int
    {
        try {
            $since = Carbon::parse((string) $this->option('since'))->startOfDay();
        } catch (\Throwable) {
            $this->error('Invalid --since date. Use YYYY-MM-DD.');
            return self::FAILURE;
        }

        $channels = WhatnotChannel::query()
            ->where('include_in_import', true)
            ->where('status', 'active')
            ->when($this->option('channel'), function ($query, $value) {
                $value = ltrim(trim((string) $value), '@');
                $query->where(function ($q) use ($value) {
                    if (is_numeric($value)) $q->orWhere('id', (int) $value);
                    $q->orWhere('name', $value)->orWhere('whatnot_username', $value);
                });
            })
            ->orderBy('id')
            ->get();

        if ($channels->isEmpty()) {
            $this->error('No matching active Whatnot channels found.');
            return self::FAILURE;
        }

        $this->info('WHATNOT REPORTING AUDIT');
        $this->line('Reporting window: ' . $since->toDateString() . ' through ' . today()->toDateString());
        $this->line('Gross = Whatnot reported show sales. Whatnot Payout = Whatnot estimated net/settlement. Business Net = Whatnot payout + tips - product cost - show payouts/profit share.');
        $this->newLine();

        foreach ($channels as $channel) {
            $base = Show::query()
                ->where('whatnot_channel_id', $channel->id)
                ->whereDate('show_date', '>=', $since->toDateString())
                ->whereDate('show_date', '<=', today()->toDateString());

            $completed = (clone $base)->whereNotIn('status', ['cancelled']);
            $totalShows = (clone $base)->count();
            $cancelled = (clone $base)->where('status', 'cancelled')->count();
            $gross = (float) (clone $completed)->sum('gross_revenue');
            $whatnotNet = (float) (clone $completed)->sum('whatnot_net');
            $completedEarnings = (float) (clone $completed)->sum('completed_earnings');
            $tips = (float) (clone $completed)->sum('tips');
            $units = (int) (clone $completed)->sum('units_sold');
            $giveaways = (int) (clone $completed)->sum('giveaways_count');
            $buyers = (int) (clone $completed)->sum('buyers_count');
            $businessNet = 0.0;
            (clone $completed)->with(['latestDeductionRequest.lines', 'streamerLogEntry'])
                ->withSum('payouts', 'calculated_payout')
                ->chunkById(200, function ($shows) use (&$businessNet) {
                    foreach ($shows as $show) {
                        $businessNet += (float) ($show->profitAndLoss()['margin'] ?? 0);
                    }
                });

            // Preserve the financial totals above. Coverage is a separate
            // question: upcoming/live shows and verified zero sales are not gaps.
            $eligible = (clone $completed)->readyForAnalytics()
                ->withCount(['shipments', 'orders'])->get();
            $coverageIssues = function (Show $show): array {
                $issues = [];
                if (! in_array($show->analytics_sync_status, ['complete', 'unavailable'], true)
                    && ($show->gross_revenue === null || $show->whatnot_net === null
                        || ((float) $show->gross_revenue === 0.0 && (float) $show->whatnot_net === 0.0))) {
                    $issues[] = 'analytics';
                }
                if ((float) $show->gross_revenue > 0) {
                    if ((int) $show->shipments_count === 0) $issues[] = 'shipments';
                    if ((int) $show->orders_count === 0) $issues[] = 'orders';
                }
                return $issues;
            };
            $issuesById = $eligible->mapWithKeys(fn (Show $show) => [$show->id => $coverageIssues($show)]);
            $missingAnalytics = $issuesById->filter(fn ($issues) => in_array('analytics', $issues, true))->count();
            $noShipments = $issuesById->filter(fn ($issues) => in_array('shipments', $issues, true))->count();
            $noOrders = $issuesById->filter(fn ($issues) => in_array('orders', $issues, true))->count();

            $this->info($channel->name . ' (@' . $channel->whatnot_username . ')');
            $this->table(
                ['Shows', 'Cancelled', 'Gross', 'Whatnot Payout', 'Business Net', 'Completed Earn.', 'Tips', 'Units', 'Giveaways', 'Buyers'],
                [[
                    $totalShows,
                    $cancelled,
                    '$' . number_format($gross, 2),
                    '$' . number_format($whatnotNet, 2),
                    '$' . number_format($businessNet, 2),
                    '$' . number_format($completedEarnings, 2),
                    '$' . number_format($tips, 2),
                    $units,
                    $giveaways,
                    $buyers,
                ]]
            );
            $this->line("Ended-show coverage gaps (".$eligible->count()." eligible; shipment/order gaps are review candidates): {$missingAnalytics} missing analytics · {$noShipments} with no shipments · {$noOrders} with no orders");

            $sources = ShowIngestionLog::query()
                ->where('whatnot_channel_id', $channel->id)
                ->whereIn('source', ['whatnot_show_analytics', 'whatnot_orders', 'whatnot_shipments', 'whatnot_ledger'])
                ->where('created_at', '>=', $since)
                ->orderByDesc('created_at')
                ->get()
                ->groupBy('source');

            $sourceRows = [];
            foreach (['whatnot_show_analytics', 'whatnot_orders', 'whatnot_shipments', 'whatnot_ledger'] as $source) {
                $logs = $sources->get($source, collect());
                $last = $logs->first();
                $sourceRows[] = [
                    ShowIngestionLog::sourceLabels()[$source] ?? $source,
                    $last?->created_at?->format('Y-m-d H:i') ?? 'Never',
                    $logs->where('status', 'success')->count(),
                    $logs->where('status', 'partial')->count(),
                    $logs->where('status', 'failed')->count(),
                    $last?->summary() ?? 'No runs in window',
                ];
            }

            $this->table(['Source', 'Last Run', 'OK', 'Partial', 'Failed', 'Last Result'], $sourceRows);

            $this->line('Legacy ingestion log history is separate from Seller API synchronization.');
            $apiHealth = \Illuminate\Support\Facades\DB::table('whatnot_sync_health')
                ->where('whatnot_channel_id', $channel->id)->orderBy('mode')->get();
            if ($apiHealth->isNotEmpty()) {
                $this->table(['API mode', 'Last run', 'Last success', 'Result', 'Orders incomplete'],
                    $apiHealth->map(fn ($row) => [
                        $row->mode, $row->last_run_at, $row->last_success_at,
                        $row->last_run_ok === null ? 'unknown' : ($row->last_run_ok ? 'OK' : 'failed'),
                        $row->orders_incomplete === null ? 'n/a' : ($row->orders_incomplete ? 'yes' : 'no'),
                    ])->all());
            }

            $details = (clone $base)
                ->when($this->option('missing-only'), fn ($query) => $query->whereIn('id', $issuesById->filter(fn ($issues) => ! empty($issues))->keys()->all()))
                ->withCount(['shipments', 'orders'])
                ->with(['latestDeductionRequest.lines', 'streamerLogEntry'])
                ->withSum('payouts', 'calculated_payout')
                ->orderByDesc('show_date')
                ->orderByDesc('id')
                ->limit(max(1, min(1000, (int) $this->option('limit'))))
                ->get();

            $rows = $details->map(function (Show $show) use ($issuesById) {
                $issues = $issuesById->get($show->id, []);

                $pnl = $show->profitAndLoss();

                return [
                    $show->id,
                    $show->show_date?->format('Y-m-d') ?? '—',
                    str($show->title)->limit(38),
                    $show->status,
                    '$' . number_format((float) ($show->gross_revenue ?? 0), 2),
                    '$' . number_format((float) ($show->whatnot_net ?? 0), 2),
                    '$' . number_format((float) ($pnl['margin'] ?? 0), 2),
                    (int) $show->orders_count,
                    (int) $show->shipments_count,
                    $issues ? implode(', ', $issues) : ($issuesById->has($show->id) ? 'no flagged gaps' : 'not eligible'),
                    $show->last_synced_at?->format('m-d H:i') ?? 'never',
                ];
            })->all();

            if ($rows !== []) {
                $this->table(['ID', 'Date', 'Show', 'Status', 'Gross', 'Whatnot Payout', 'Business Net', 'Orders', 'Ships', 'Missing', 'Last Sync'], $rows);
            }

            $this->newLine();
        }

        $this->line('Gross and Whatnot Payout come from imported Whatnot show analytics. Business Net is VortexOps-calculated after product cost and show payouts/profit share. Ledger refreshes remain the source for later refunds/cancellations/adjustments when Whatnot exposes them.');

        return self::SUCCESS;
    }
}
