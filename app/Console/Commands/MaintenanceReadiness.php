<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MaintenanceReadiness extends Command
{
    protected $signature = 'maintenance:readiness {--strict : Fail when automated readiness checks flag issues} {--verify-backup : Also read and verify the latest local backup} {--verify-mirror : Verify the latest backup and configured mirror} {--database : Include read-only database and workload diagnostics}';
    protected $description = 'Read-only production readiness checks; no cleanup, migrations or financial changes';

    public function handle(): int
    {
        $this->table(['Check', 'Result'], [
            ['Environment', app()->environment()],
            ['Debug', config('app.debug') ? 'ON — review' : 'off'],
            ['Database driver', DB::connection()->getDriverName()],
            ['Cache driver', config('cache.default')],
            ['Queue driver', config('queue.default')],
            ['Failed jobs (retained)', Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 'table unavailable'],
        ]);

        if (DB::connection()->getDriverName() === 'mysql') {
            $tables = DB::select("SELECT TABLE_NAME AS name, TABLE_ROWS AS estimated_rows,
                ROUND(DATA_LENGTH / 1048576, 2) AS data_mb,
                ROUND(INDEX_LENGTH / 1048576, 2) AS index_mb
                FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                ORDER BY DATA_LENGTH + INDEX_LENGTH DESC LIMIT 20");
            $this->table(['Table', 'Estimated rows', 'Data MiB', 'Index MiB'],
                array_map(fn ($row) => array_values((array) $row), $tables));
            $total = DB::selectOne("SELECT ROUND(SUM(DATA_LENGTH + INDEX_LENGTH) / 1048576, 2) AS total_mb
                FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()");
            $this->line('Estimated database allocation MiB: '.($total->total_mb ?? 'unknown'));
        }

        $checks = [];
        if (Schema::hasTable('whatnot_sync_health')) {
            $checks['Whatnot sync'] = $this->call('whatnot:sync-health', ['--strict' => true]);
        }
        $checks['Inventory coverage'] = $this->call('inventory:preview-fifo');
        $checks['System health'] = $this->call('health:check', ['--strict' => true]);
        if ($this->option('database')) {
            $checks['Database diagnostics'] = $this->call('maintenance:database', ['--slow' => true]);
        }
        if ($this->option('verify-backup') || $this->option('verify-mirror')) {
            $checks['Backup integrity'] = $this->call('db:verify-backup', ['--verify-mirror' => (bool) $this->option('verify-mirror')]);
        } else {
            $this->line('Backup integrity not checked in this run; use --verify-backup.');
        }
        if (app()->environment('production')) {
            $this->table(['Security configuration', 'Result'], [
                ['HTTPS application URL', str_starts_with((string) config('app.url'), 'https://') ? 'PASS' : 'REVIEW'],
                ['Secure session cookie', config('session.secure') === true ? 'PASS' : 'REVIEW'],
                ['HTTP-only session cookie', config('session.http_only') === true ? 'PASS' : 'REVIEW'],
                ['SameSite cookie', in_array(config('session.same_site'), ['lax', 'strict'], true) ? 'PASS' : 'REVIEW'],
                ['Application key configured', filled(config('app.key')) ? 'PASS' : 'REVIEW'],
            ]);
            $checks['Session security configuration'] = config('session.secure') === true
                && config('session.http_only') === true
                && in_array(config('session.same_site'), ['lax', 'strict'], true)
                && str_starts_with((string) config('app.url'), 'https://')
                && filled(config('app.key')) ? self::SUCCESS : self::FAILURE;
        }
        $checks['Production debug disabled'] = app()->environment('production') && config('app.debug') ? self::FAILURE : self::SUCCESS;
        $this->table(['Automated check', 'Result'], collect($checks)->map(fn ($code, $name) => [$name, $code === 0 ? 'PASS' : 'REVIEW'])->values()->all());
        $this->warn('Read-only diagnostics. Backup restoration, payroll regressions, source reconciliation and access controls require independent verification.');
        return $this->option('strict') && count(array_filter($checks)) ? self::FAILURE : self::SUCCESS;
    }
}
