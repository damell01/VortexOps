<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps the database small without losing anything the app uses.
 *
 * Kept forever: shows, orders, ledger entries (every shipping adjustment,
 * refund and correction), their show/streamer matches and every decision a
 * person made, pay runs and payouts, and each real change to a show.
 *
 * Trimmed after a while:
 *  - saved Whatnot API responses: the newest 20 of each feed and the last
 *    day are kept (they are applied as they arrive; the API can be asked again);
 *  - the raw copy kept beside ledger entries and orders after 30 days: only
 *    the keys the app still reads (IDs, livestream evidence, labels) stay;
 *  - automatic ledger-match history after 30 days (people's decisions stay);
 *  - "changes" that did not change anything (same old and new value);
 *  - import logs and sync audits after 30 days, failed jobs after 30 days,
 *    the HTML copy of sent emails after 30 days, read notifications after
 *    60 days, the activity log after 90 days;
 *  - Whatnot webhook deliveries once handled for 30 days (failed: 90 days);
 *  - automatic show changes (the API sync and the system) after 180 days;
 *    every change a person made stays;
 *  - Whatnot value-history observations after 180 days, except the newest
 *    one of each field, which the next sync compares against;
 *  - label print jobs after 90 days, scanner logs after a year;
 *  - finished queue batches after 7 days, expired database-cache rows, and
 *    login sessions idle for more than 7 days.
 *
 * Dry run by default: it says what it would remove. --apply removes it, in
 * small batches, and --optimize then hands the space back to the disk.
 */
class StorageTrim extends Command
{
    protected $signature = 'storage:trim {--apply : Remove it (otherwise only report)} {--optimize : Rebuild trimmed tables afterwards so MySQL returns the space} {--snapshots-only : Only the saved Whatnot API responses (run hourly; they pile up fast)}';

    protected $description = 'Trim saved API responses, old raw copies, logs and no-op history (dry run unless --apply)';

    /** Raw keys the app still reads; everything else in an old raw copy goes. */
    private const LEDGER_KEEP = ['ledger_transaction_id', 'livestream_id', 'live_id', 'whatnot_live_id', 'source_live_id', 'order_id', 'order_hash', 'shipment_id', 'listing_id'];

    private const ORDER_KEEP = ['livestream_id', 'live_id', 'whatnot_live_id', 'source_live_id', 'order_id', 'shipment_id', 'lot_number', 'documents', 'status', 'detail_url', 'open_url'];

    private bool $apply = false;

    /** @var array<string, bool> */
    private array $touched = [];

    public function handle(): int
    {
        $this->apply = (bool) $this->option('apply');
        $this->info($this->apply ? 'Trimming…' : 'Dry run: nothing is removed. Add --apply to trim.');

        $rows = [];
        $rows[] = $this->snapshots();
        if ($this->option('snapshots-only')) {
            $this->table(['What', 'Table', $this->apply ? 'Removed / slimmed' : 'Would remove / slim'], array_values(array_filter($rows)));

            return self::SUCCESS;
        }
        $rows[] = $this->slimRaw('whatnot_ledger_entries', 'raw_data', self::LEDGER_KEEP, 30);
        $rows[] = $this->slimRaw('whatnot_show_orders', 'raw_data', self::ORDER_KEEP, 30);
        $rows[] = $this->deleteWhere('ledger_attribution_events', 'automatic match history older than 30 days',
            fn ($q) => $q->whereNull('actor_id')->where('created_at', '<', now()->subDays(30)));
        $rows[] = $this->deleteWhere('show_change_logs', 'changes with the same old and new value',
            fn ($q) => $q->whereColumn('old_value', 'new_value'));
        $rows[] = $this->deleteWhere('show_ingestion_logs', 'import log older than 30 days', fn ($q) => $q->where('created_at', '<', now()->subDays(30)));
        $rows[] = $this->deleteWhere('whatnot_api_sync_audits', 'sync audits older than 30 days', fn ($q) => $q->where('created_at', '<', now()->subDays(30)));
        $rows[] = $this->deleteWhere('failed_jobs', 'failed jobs older than 30 days', fn ($q) => $q->where('failed_at', '<', now()->subDays(30)));
        $rows[] = $this->deleteWhere('notifications', 'read notifications older than 60 days', fn ($q) => $q->whereNotNull('read_at')->where('read_at', '<', now()->subDays(60)));
        // File Hub history (downloads, permission changes, versions) is an audit trail, so it stays.
        $rows[] = $this->deleteWhere('activity_log', 'activity log older than 90 days (File Hub history stays)',
            fn ($q) => $q->where('created_at', '<', now()->subDays(90))->where(fn ($w) => $w->whereNull('log_name')->orWhere('log_name', '!=', 'file_hub')));
        $rows[] = $this->clearColumn('email_logs', 'html', 'email copies older than 30 days', fn ($q) => $q->where('created_at', '<', now()->subDays(30)));
        $rows[] = $this->deleteWhere('whatnot_api_webhook_events', 'handled webhook deliveries older than 30 days (failed: 90)',
            fn ($q) => $q->where(fn ($w) => $w->where(fn ($done) => $done->whereNotNull('processed_at')->where('received_at', '<', now()->subDays(30)))
                ->orWhere('received_at', '<', now()->subDays(90))));
        $rows[] = $this->deleteWhere('show_change_logs', 'automatic show changes older than 180 days (people\'s edits stay)',
            fn ($q) => $q->where(fn ($w) => $w->where('source', \App\Services\WhatnotApiShowImporter::SOURCE)->orWhere('changed_by', 'system'))
                ->where('created_at', '<', now()->subDays(180)));
        $rows[] = $this->observedValues();
        $rows[] = $this->deleteWhere('fulfillment_print_jobs', 'label print jobs older than 90 days', fn ($q) => $q->where('created_at', '<', now()->subDays(90)));
        $rows[] = $this->deleteWhere('scan_logs', 'scanner log older than a year', fn ($q) => $q->where('scanned_at', '<', now()->subYear()));
        $rows[] = $this->deleteKeyed('job_batches', 'id', 'finished queue batches older than 7 days',
            fn ($q) => $q->whereNotNull('finished_at')->where('finished_at', '<', now()->subDays(7)->getTimestamp()));
        $rows[] = $this->deleteKeyed('cache', 'key', 'expired database-cache rows', fn ($q) => $q->where('expiration', '<', now()->getTimestamp()));
        $rows[] = $this->deleteKeyed('sessions', 'id', 'login sessions idle more than 7 days', fn ($q) => $q->where('last_activity', '<', now()->subDays(7)->getTimestamp()));

        $this->table(['What', 'Table', $this->apply ? 'Removed / slimmed' : 'Would remove / slim'], array_values(array_filter($rows)));

        if ($this->apply && $this->option('optimize')) {
            $this->optimize();
        }

        return self::SUCCESS;
    }

    /**
     * Saved API responses are read right after they are captured (to apply
     * them) and the newest few are shown on the API status page. Keep the
     * newest 20 of each channel's feed plus anything from the last day.
     */
    /**
     * Whatnot API responses are saved whole (encrypted) every time a sync sees
     * a change, which is all day: kept a day with 20 per feed, they reached
     * 2.4 GB and most of every backup. They are only for looking into a sync,
     * so the newest few and the last couple of hours are plenty. Runs hourly.
     */
    private const SNAPSHOT_KEEP = 5;

    private const SNAPSHOT_MIN_AGE_HOURS = 2;

    private function snapshots(): ?array
    {
        if (! Schema::hasTable('whatnot_api_snapshots')) return null;
        $groups = DB::table('whatnot_api_snapshots')->select('whatnot_channel_id', 'resource')->distinct()->get();
        $count = 0;
        foreach ($groups as $group) {
            $keepFrom = DB::table('whatnot_api_snapshots')->where('whatnot_channel_id', $group->whatnot_channel_id)->where('resource', $group->resource)
                ->orderByDesc('id')->skip(self::SNAPSHOT_KEEP - 1)->value('id');
            if ($keepFrom === null) continue;
            $query = fn () => DB::table('whatnot_api_snapshots')->where('whatnot_channel_id', $group->whatnot_channel_id)->where('resource', $group->resource)
                ->where('id', '<', $keepFrom)->where('fetched_at', '<', now()->subHours(self::SNAPSHOT_MIN_AGE_HOURS));
            $count += $query()->count();
            if ($this->apply) {
                do {
                    $ids = $query()->orderBy('id')->limit(500)->pluck('id');
                    DB::table('whatnot_api_snapshots')->whereIn('id', $ids)->delete();
                } while ($ids->isNotEmpty());
            }
        }
        if ($this->apply && $count) $this->touched['whatnot_api_snapshots'] = true;

        return ['Saved Whatnot API responses older than '.self::SNAPSHOT_MIN_AGE_HOURS.' hours (newest '.self::SNAPSHOT_KEEP.' of each feed kept)', 'whatnot_api_snapshots', number_format($count)];
    }

    /** Old raw copies: keep only the keys the app reads, plus every "_"-prefixed evidence key. */
    private function slimRaw(string $table, string $column, array $keep, int $days): ?array
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) return null;
        $slimmed = 0;
        $saved = 0;
        DB::table($table)->select(['id', $column])->whereNotNull($column)->where('created_at', '<', now()->subDays($days))
            ->orderBy('id')->chunkById(1000, function ($rows) use ($table, $column, $keep, &$slimmed, &$saved) {
                foreach ($rows as $row) {
                    $raw = json_decode((string) $row->{$column}, true);
                    if (! is_array($raw)) continue;
                    $slim = array_filter($raw, fn ($value, $key) => in_array($key, $keep, true) || str_starts_with((string) $key, '_'), ARRAY_FILTER_USE_BOTH);
                    if (count($slim) === count($raw)) continue;
                    $encoded = $slim === [] ? null : json_encode($slim, JSON_UNESCAPED_SLASHES);
                    $saved += strlen((string) $row->{$column}) - strlen((string) $encoded);
                    $slimmed++;
                    if ($this->apply) DB::table($table)->where('id', $row->id)->update([$column => $encoded]);
                }
            });
        if ($this->apply && $slimmed) $this->touched[$table] = true;

        return ["Raw copies older than {$days} days (IDs and evidence kept), about " . $this->size($saved), $table, number_format($slimmed)];
    }

    /**
     * Each value-history row records what a Whatnot field read at one time.
     * The newest one per field is what the next sync compares against, so it
     * always stays; older ones go after 180 days.
     */
    private function observedValues(): ?array
    {
        $table = 'whatnot_api_observed_values';
        if (! Schema::hasTable($table)) return null;
        $cutoff = now()->subDays(180);
        $removed = 0;
        DB::table($table)->select(['id', 'whatnot_channel_id', 'resource', 'source_id', 'field', 'observed_at'])
            ->where('observed_at', '<', $cutoff)->orderBy('id')
            ->chunkById(500, function ($rows) use ($table, &$removed) {
                $stale = [];
                foreach ($rows as $row) {
                    $newer = DB::table($table)->where('whatnot_channel_id', $row->whatnot_channel_id)->where('resource', $row->resource)
                        ->where('source_id', $row->source_id)->where('field', $row->field)
                        ->where(fn ($q) => $q->where('observed_at', '>', $row->observed_at)->orWhere(fn ($same) => $same->where('observed_at', $row->observed_at)->where('id', '>', $row->id)))
                        ->exists();
                    if ($newer) $stale[] = $row->id;
                }
                $removed += count($stale);
                if ($this->apply && $stale) DB::table($table)->whereIn('id', $stale)->delete();
            });
        if ($this->apply && $removed) $this->touched[$table] = true;

        return ['Value history older than 180 days (the newest of each field stays)', $table, number_format($removed)];
    }

    /** For tables keyed by something other than an auto-increment id (cache, sessions, job batches). */
    private function deleteKeyed(string $table, string $key, string $label, \Closure $where): ?array
    {
        if (! Schema::hasTable($table)) return null;
        $count = $where(DB::table($table))->count();
        if ($this->apply && $count) {
            do {
                $keys = $where(DB::table($table))->limit(1000)->pluck($key);
                DB::table($table)->whereIn($key, $keys)->delete();
            } while ($keys->count() === 1000);
            $this->touched[$table] = true;
        }

        return [ucfirst($label), $table, number_format($count)];
    }

    private function deleteWhere(string $table, string $label, \Closure $where): ?array
    {
        if (! Schema::hasTable($table)) return null;
        $count = $where(DB::table($table))->count();
        if ($this->apply && $count) {
            do {
                $ids = $where(DB::table($table))->orderBy('id')->limit(1000)->pluck('id');
                DB::table($table)->whereIn('id', $ids)->delete();
            } while ($ids->isNotEmpty());
            $this->touched[$table] = true;
        }

        return [ucfirst($label), $table, number_format($count)];
    }

    private function clearColumn(string $table, string $column, string $label, \Closure $where): ?array
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) return null;
        $count = $where(DB::table($table))->whereNotNull($column)->count();
        if ($this->apply && $count) {
            $where(DB::table($table))->whereNotNull($column)->update([$column => null]);
            $this->touched[$table] = true;
        }

        return [ucfirst($label) . ' (the record stays)', $table, number_format($count)];
    }

    /** InnoDB keeps freed pages until a table is rebuilt; this hands them back to the disk. */
    private function optimize(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->line('Rebuild skipped: not MySQL.');

            return;
        }
        // Rebuilds can need a second copy of the table and indexes. Check
        // the actual MySQL data directory, not the application filesystem.
        $datadir = DB::selectOne('SELECT @@datadir AS path')->path ?? null;
        if (! is_string($datadir) || ! is_dir($datadir) || ! is_readable($datadir)) {
            $this->warn('Rebuild skipped: MySQL data-directory free space cannot be verified locally.');
            return;
        }
        foreach (array_keys($this->touched) as $table) {
            $allocation = DB::selectOne('SELECT DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
            $bytes = (int) ($allocation->bytes ?? 0);
            $free = @disk_free_space($datadir);
            $total = @disk_total_space($datadir);
            // Conservative floor: twice the allocation plus a 5 GiB reserve.
            if ($bytes <= 0 || $free === false || $total === false || $total <= 0
                || $free < 2 * $bytes + 5 * 1024 ** 3 || $free / $total < 0.15) {
                $this->warn("Rebuild skipped for {$table}: insufficient or unverifiable disk headroom.");
                continue;
            }
            $this->line("Rebuilding {$table}…");
            DB::statement('OPTIMIZE TABLE `' . str_replace('`', '', $table) . '`');
        }
    }

    private function size(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $value = max(0, $bytes);
        while ($value >= 1024 && $i < 3) { $value /= 1024; $i++; }

        return round($value, 1) . ' ' . $units[$i];
    }
}
