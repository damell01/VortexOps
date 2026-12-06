<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WhatnotSyncHealth extends Command
{
    protected $signature = 'whatnot:sync-health {--max-age=10 : Maximum minutes since successful fresh sync} {--fail-on-stale} {--strict : Fail for any reported maintenance issue} {--alert : Log actionable stale/backlog warnings, deduplicated for one hour}';
    protected $description = 'Report per-channel Whatnot API freshness, failures, and order pagination backlog without changing locks';

    public function handle(): int
    {
        $maxAge = max(1, (int) $this->option('max-age'));
        $stale = 0;
        $affected = 0;
        $channels = DB::table('whatnot_api_connections')->where('enabled', true)->where('sync_enabled', true)->pluck('whatnot_channel_id');
        foreach ($channels as $channel) {
            $key = 'whatnot:sync-health:'.$channel.':fresh';
            $row = DB::table('whatnot_sync_health')->where('whatnot_channel_id', $channel)->where('mode', 'fresh')->first();
            $catchup = DB::table('whatnot_sync_health')->where('whatnot_channel_id', $channel)->where('mode', 'catchup')->first();
            $success = $row?->last_success_at ?? Cache::get($key.':last_success');
            $result = $row ? [
                'ok' => $row->last_run_ok === null ? null : (bool) $row->last_run_ok,
                'duration_seconds' => $row->duration_seconds,
                'orders' => ['pages' => $row->orders_pages, 'incomplete' => $row->orders_incomplete === null ? null : (bool) $row->orders_incomplete],
                'errors' => json_decode($row->errors ?? '[]', true) ?: [],
            ] : Cache::get($key.':last_result', []);
            $age = $success ? max(0, \Carbon\Carbon::parse($success)->diffInMinutes(now(), false)) : null;
            $isStale = $age === null || $age > $maxAge;
            if ($isStale) $stale++;
            $orders = $result['orders'] ?? [];
            // A bounded fresh scan is not a historical coverage guarantee.
            // Monitor each scheduled lane and the last completed catch-up separately.
            $modes = DB::table('whatnot_sync_health')->where('whatnot_channel_id', $channel)
                ->whereIn('mode', ['catchup', 'recent', 'analytics', 'finance'])->get()->keyBy('mode');
            $resources = [];
            $issues = [];
            if ($isStale) $issues[] = 'fresh_stale';
            if (($result['ok'] ?? null) === false) $issues[] = 'fresh_failed';
            foreach (['catchup' => 30, 'recent' => 30, 'analytics' => 60, 'finance' => 180] as $mode => $minutes) {
                $record = $modes->get($mode);
                $last = $record?->last_success_at;
                $late = ! $last || \Carbon\Carbon::parse($last)->lt(now()->subMinutes($minutes));
                $failed = $record?->last_run_ok !== null && ! (bool) $record->last_run_ok;
                $resources[$mode] = [
                    'last_success' => $last, 'stale' => $late, 'failed' => $failed,
                    'last_run' => $record?->last_run_at,
                    'orders_incomplete' => $record?->orders_incomplete === null ? null : (bool) $record->orders_incomplete,
                    'errors' => json_decode($record?->errors ?? '[]', true) ?: [],
                ];
                if ($late) $issues[] = $mode.'_stale';
                if ($failed) $issues[] = $mode.'_failed';
            }
            if (! $catchup?->last_complete_at || \Carbon\Carbon::parse($catchup->last_complete_at)->lt(now()->subHours(6))) {
                $issues[] = 'catchup_coverage_overdue';
            }
            if ($issues !== []) $affected++;
            if ($this->option('alert')) {
                foreach ($issues as $reason) {
                    $alertKey = 'whatnot:sync-alert:'.$channel.':'.$reason;
                    if (Cache::add($alertKey, true, now()->addHour())) {
                        Log::warning('Whatnot API sync requires attention', ['channel' => $channel, 'reason' => $reason, 'age_minutes' => $age, 'resources' => $resources, 'errors' => $result['errors'] ?? []]);
                    }
                }
            }
            $this->line(json_encode([
                'channel' => $channel,
                'maintenance_issues' => $issues,
                'resources' => $resources,
                'last_success' => $success,
                'age_minutes' => $age === null ? null : round($age, 1),
                'stale' => $isStale,
                'last_run_ok' => $result['ok'] ?? null,
                'duration_seconds' => $result['duration_seconds'] ?? null,
                'orders_pages' => $orders['pages'] ?? null,
                'orders_incomplete' => $orders['incomplete'] ?? null,
                'consecutive_incomplete' => $row?->consecutive_incomplete ?? null,
                'catchup_last_complete' => $catchup?->last_complete_at,
                'catchup_last_run' => $catchup?->last_run_at,
                'catchup_incomplete' => $catchup?->orders_incomplete === null ? null : (bool) $catchup->orders_incomplete,
                'errors' => $result['errors'] ?? [],
            ]));
        }
        if ($stale) $this->warn($stale.' channel(s) lack a recent successful fresh sync.');
        return (($stale && $this->option('fail-on-stale')) || ($affected && $this->option('strict'))) ? self::FAILURE : self::SUCCESS;
    }
}
