<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\User;
use App\Notifications\SystemHealthAlert;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class CheckSystemHealth extends Command
{
    /** How long an unchanged set of issues stays quiet before re-alerting. */
    private const RENOTIFY_AFTER_MINUTES = 60;

    protected $signature = 'health:check {--notify : Notify super admins only (database + email) on issues} {--strict : Return failure when health issues exist}';
    protected $description = 'Check queue, disk, and failed jobs; notify super admins only when problems are detected';

    public function handle(): int
    {
        $issues = [];

        $failed = DB::table('failed_jobs')->count();
        if ($failed > 0) {
            $issues[] = "{$failed} failed job(s) in the queue";
        }

        $connection = (string) config('queue.default');
        $driver = config("queue.connections.{$connection}.driver");
        if (in_array($driver, ['redis', 'database'], true)) {
            try {
                $queue = (string) config("queue.connections.{$connection}.queue", 'default');
                $pending = \Illuminate\Support\Facades\Queue::connection($connection)->size($queue);
                if ($pending > 100) {
                    $issues[] = "Queue backlog: {$pending} jobs on configured default queue (includes delayed/reserved jobs depending on driver)";
                }
            } catch (\Throwable) {
                $issues[] = 'Configured queue size unavailable — check queue connectivity';
            }
        }

        $workerHeartbeat = Setting::get('worker_last_heartbeat');
        if (! $workerHeartbeat && app()->environment('production') && in_array($driver, ['redis', 'database'], true)) {
            $issues[] = 'Queue worker heartbeat missing';
        }
        if ($workerHeartbeat) {
            $ts = \Carbon\Carbon::parse($workerHeartbeat);
            if ($ts->lt(now()->subMinutes(10))) {
                $issues[] = "Queue worker heartbeat is stale ({$ts->diffForHumans()}) — worker may be down";
            }
        }

        $apiActive = app()->environment('production')
            && config('services.whatnot_seller.live_requests_enabled', false)
            && config('services.whatnot_seller.sync_scheduler_enabled', false)
            && config('services.whatnot_seller.contract_verified', false);
        $apiChannels = $apiActive ? \App\Models\WhatnotApiConnection::query()
            ->where('enabled', true)->where('sync_enabled', true)
            ->pluck('whatnot_channel_id')->unique() : collect();
        foreach ($apiChannels as $channel) {
            $rows = DB::table('whatnot_sync_health')->where('whatnot_channel_id', $channel)->get()->keyBy('mode');
            foreach (['fresh' => 10, 'catchup' => 30, 'recent' => 30, 'analytics' => 60, 'finance' => 180] as $mode => $minutes) {
                $row = $rows->get($mode);
                if (! $row || ! $row->last_success_at || \Carbon\Carbon::parse($row->last_success_at)->lt(now()->subMinutes($minutes))) {
                    $issues[] = "Whatnot Seller API channel {$channel}: {$mode} sync overdue";
                } elseif (! $row->last_run_ok) {
                    $issues[] = "Whatnot Seller API channel {$channel}: {$mode} last run failed";
                }
            }
        }

        $lastImportSuccess = Setting::get('whatnot_last_import_success_at');
        $legacyConfigured = config('vortex.whatnot.scraper_schedule', false)
            && DB::table('whatnot_channels')->where('include_in_import', true)
                ->whereNotIn('id', $apiChannels->all())->exists();
        if ($legacyConfigured && (! $lastImportSuccess || \Carbon\Carbon::parse($lastImportSuccess)->lt(now()->subHours(2)))) {
            $issues[] = 'Whatnot legacy scraper import overdue';
        }

        $schedulerHeartbeat = Setting::get('scheduler_last_heartbeat');
        if (! $schedulerHeartbeat || \Carbon\Carbon::parse($schedulerHeartbeat)->lt(now()->subMinutes(10))) {
            $issues[] = 'Scheduler heartbeat missing or overdue';
        }

        if (app()->environment('production')) {
            $backups = glob(storage_path('app/backups/*.sql.gz.sha256')) ?: [];
            $freshBackup = false;
            foreach ($backups as $checksum) {
                $dump = substr($checksum, 0, -7);
                if (is_file($dump) && filesize($dump) >= 128 && filemtime($dump) >= now()->subHours(30)->timestamp) {
                    $freshBackup = true;
                    break;
                }
            }
            if (! $freshBackup) $issues[] = 'No recent database backup with checksum file (30 hour limit)';
        }

        $free = disk_free_space(storage_path());
        $total = disk_total_space(storage_path());
        if ($free !== false && $total !== false && $total > 0) {
            $usedPercent = 100 * (1 - $free / $total);
            if ($usedPercent >= 85 || $free < 5 * 1024 ** 3) {
                $issues[] = sprintf('Low disk space: %s used, %.1f GiB free', $usedPercent >= 95 ? '95%+' : ($usedPercent >= 90 ? '90%+' : ($usedPercent >= 85 ? '85%+' : 'under 85%')), $free / 1024 ** 3);
            }
        }

        if (empty($issues)) {
            $this->info('System healthy.');
            if ($this->option('notify')) Setting::set('health_alert_last_signature', '');
            return self::SUCCESS;
        }

        foreach ($issues as $issue) {
            $this->warn($issue);
        }

        if ($this->option('notify') && $this->shouldNotify($issues)) {
            // Who gets it is the system_health rule in Settings → Notifications.
            $count = \App\Services\Notifier::send('system_health', new SystemHealthAlert($issues));

            $this->line("Notified {$count} user(s).");
        }

        return $this->option('strict') ? self::FAILURE : self::SUCCESS;
    }

    /** System-health alerts are intentionally never routed to ordinary admins/users. */
    private function superAdmins(): Collection
    {
        $exists = Role::where('name', 'super_admin')
            ->where('guard_name', 'web')
            ->exists();

        return $exists ? User::role('super_admin')->get() : new Collection();
    }

    private function shouldNotify(array $issues): bool
    {
        $signature = md5(implode('|', $issues));
        $lastSignature = Setting::get('health_alert_last_signature', '');
        $lastNotifiedAt = Setting::get('health_alert_last_notified_at');

        $stillFresh = $lastSignature === $signature
            && $lastNotifiedAt
            && \Carbon\Carbon::parse($lastNotifiedAt)->gt(now()->subMinutes(self::RENOTIFY_AFTER_MINUTES));

        if ($stillFresh) {
            return false;
        }

        Setting::set('health_alert_last_signature', $signature);
        Setting::set('health_alert_last_notified_at', now()->toISOString());

        return true;
    }
}
