<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DatabaseMaintenanceReport extends Command
{
    protected $signature = 'maintenance:database {--tables=25 : Maximum tables to display} {--slow : Include aggregate statement workload if available}';
    protected $description = 'Read-only database allocation, index candidates and workload diagnostics';

    public function handle(): int
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->warn('Database metadata diagnostics require MySQL or MariaDB.');
            return self::SUCCESS;
        }
        $limit = min(100, max(1, (int) $this->option('tables')));
        $tables = DB::select("SELECT TABLE_NAME AS name, TABLE_ROWS AS row_count,
            ROUND(DATA_LENGTH/1048576,2) AS data_mib, ROUND(INDEX_LENGTH/1048576,2) AS index_mib,
            ROUND(DATA_FREE/1048576,2) AS free_mib
            FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
            ORDER BY DATA_LENGTH + INDEX_LENGTH DESC LIMIT ?", [$limit]);
        $this->table(['Table', 'Estimated rows', 'Data MiB', 'Index MiB', 'Free MiB estimate'],
            array_map(fn ($row) => array_values((array) $row), $tables));
        $this->warn('Free space estimates may overlap in shared tablespaces; not guaranteed reclaimable disk space.');

        // Exact candidates only: same ordered columns, prefix lengths,
        // collation, uniqueness and index type. Functional and primary indexes
        // are excluded. Candidates still need foreign-key and plan review.
        $indexes = DB::select("SELECT TABLE_NAME AS tbl, INDEX_NAME AS idx, NON_UNIQUE AS non_unique,
            INDEX_TYPE AS kind, SEQ_IN_INDEX AS seq, COLUMN_NAME AS col,
            SUB_PART AS prefix_len, COLLATION AS direction
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
            ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX");
        $groups = collect($indexes)->groupBy('tbl');
        $duplicates = [];
        foreach ($groups as $table => $rows) {
            $seen = [];
            foreach ($rows->groupBy('idx') as $name => $parts) {
                if ($name === 'PRIMARY' || $parts->contains(fn ($part) => $part->col === null)) continue;
                $signature = json_encode($parts->map(fn ($part) => [
                    $part->non_unique, $part->kind, $part->col, $part->prefix_len, $part->direction,
                ])->values()->all());
                if (isset($seen[$signature])) {
                    $duplicates[] = [$table, $seen[$signature], $name];
                } else {
                    $seen[$signature] = $name;
                }
            }
        }
        $this->info('Exact-column duplicate index candidates (manual review only)');
        $this->table(['Table', 'Index A', 'Index B'], $duplicates);
        if (! $duplicates) $this->line('No exact-column duplicates found by this check.');

        if ($this->option('slow')) {
            try {
                // Do not display query text, bound values, or reset counters.
                $workload = DB::select("SELECT DIGEST AS digest, COUNT_STAR AS executions,
                    ROUND(SUM_TIMER_WAIT/1000000000000,2) AS total_seconds,
                    ROUND(AVG_TIMER_WAIT/1000000000,2) AS average_ms,
                    SUM_ROWS_EXAMINED AS examined
                    FROM performance_schema.events_statements_summary_by_digest
                    WHERE SCHEMA_NAME = DATABASE() AND DIGEST IS NOT NULL
                    ORDER BY SUM_TIMER_WAIT DESC LIMIT 20");
                $this->info('Statement workload since counters were last reset');
                $this->table(['Digest ID', 'Executions', 'Total sec', 'Avg ms', 'Rows examined'],
                    array_map(fn ($row) => array_values((array) $row), $workload));
                if (! $workload) $this->warn('No statement statistics available; instrumentation may be disabled.');
            } catch (\Throwable) {
                $this->warn('Statement statistics unavailable; check performance_schema configuration and grants.');
            }
        }
        $this->warn('READ ONLY — no index changes, query execution experiments, retention or optimization performed.');
        return self::SUCCESS;
    }
}
