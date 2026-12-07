<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class BackupDatabase extends Command
{
    protected $signature = 'db:backup
                            {--prune=14 : Delete local backups older than this many days (0 = keep all)}
                            {--keep=0 : Also keep only this many newest backups (0 = no limit)}';

    protected $description = 'Dump the database, verify it, write a checksum, optionally mirror it, and prune old local files';

    public function handle(): int
    {
        // Restrict dump and checksum permissions from the moment of creation.
        $previousUmask = umask(0077);
        try {
            return $this->backup();
        } finally {
            umask($previousUmask);
        }
    }

    private function backup(): int
    {
        $connection = config('database.default');

        $fullPath = match ($connection) {
            'mysql'  => $this->dumpMysql(),
            'sqlite' => $this->copySqlite(),
            default  => throw new \RuntimeException("Unsupported DB connection for backup: {$connection}"),
        };

        chmod($fullPath, 0600);
        $this->verifyBackup($fullPath, $connection);
        $checksumPath = $this->writeChecksum($fullPath);
        chmod($checksumPath, 0600);
        $this->mirrorBackup($fullPath, $checksumPath);
        $this->pruneOldBackups((int) $this->option('prune'));
        $this->keepNewest((int) $this->option('keep'));

        return self::SUCCESS;
    }

    /** Backed up without their rows (the table is still created on restore). */
    private const STRUCTURE_ONLY = ['whatnot_api_snapshots'];

    private function dumpMysql(): string
    {
        $db   = config('database.connections.mysql.database');
        $host = config('database.connections.mysql.host', '127.0.0.1');
        $port = config('database.connections.mysql.port', '3306');
        $user = config('database.connections.mysql.username');
        $pass = config('database.connections.mysql.password');

        $filename = 'backups/' . date('Y-m-d_His') . '_' . $db . '.sql.gz';
        $fullPath = storage_path('app/' . $filename);

        $this->ensureDir(dirname($fullPath));

        $cnfFile = tempnam(sys_get_temp_dir(), 'mybackup');
        file_put_contents($cnfFile, "[client]\npassword={$pass}\n");
        chmod($cnfFile, 0600);

        try {
            // MySQL/MariaDB require --defaults-extra-file to be the first
            // command-line option after mysqldump. When it appears later,
            // some client versions parse it as a server variable and fail
            // with "unknown variable 'defaults-extra-file=...'".
            // Raw Whatnot API copies are backed up as structure only: they can
            // always be fetched again and were most of every backup (1.5 GB+).
            $base = sprintf('mysqldump --defaults-extra-file=%s --single-transaction --quick -h %s -P %s -u %s',
                escapeshellarg($cnfFile), escapeshellarg($host), escapeshellarg($port), escapeshellarg($user));
            $skip = array_values(array_filter(self::STRUCTURE_ONLY, fn ($t) => \Illuminate\Support\Facades\Schema::hasTable($t)));
            $ignore = implode(' ', array_map(fn ($t) => '--ignore-table='.escapeshellarg($db.'.'.$t), $skip));
            $cmd = sprintf(
                'set -o pipefail; { %s --routines --triggers %s %s%s; } | gzip -1 > %s',
                $base, $ignore, escapeshellarg($db),
                $skip ? sprintf(' && %s --no-data %s %s', $base, escapeshellarg($db), implode(' ', array_map('escapeshellarg', $skip))) : '',
                escapeshellarg($fullPath),
            );

            $output = [];
            $exit = 0;
            exec('/bin/bash -c ' . escapeshellarg($cmd) . ' 2>&1', $output, $exit);

            if ($exit !== 0) {
                @unlink($fullPath);
                throw new \RuntimeException('mysqldump failed: ' . implode("\n", $output));
            }
        } finally {
            @unlink($cnfFile);
        }

        $size = round(filesize($fullPath) / 1024, 1);
        $this->info("MySQL backup saved → storage/app/{$filename} ({$size} KB)");

        return $fullPath;
    }

    private function copySqlite(): string
    {
        $source = config('database.connections.sqlite.database');
        $filename = 'backups/' . date('Y-m-d_His') . '_database.sqlite';
        $fullPath = storage_path('app/' . $filename);

        $this->ensureDir(dirname($fullPath));

        if (!is_string($source) || !is_file($source)) {
            throw new \RuntimeException('SQLite backup requires an existing file database.');
        }
        // A file copy misses committed WAL pages and can capture a partially
        // written database. SQLite creates a consistent online snapshot here.
        if (file_exists($fullPath)) {
            $fullPath = substr($fullPath, 0, -7).'_'.bin2hex(random_bytes(4)).'.sqlite';
        }
        $sourceDb = new \PDO('sqlite:'.$source);
        $sourceDb->exec('VACUUM INTO '.$sourceDb->quote($fullPath));
        $sourceDb = null;

        $filename = 'backups/'.basename($fullPath);
        $size = round(filesize($fullPath) / 1024, 1);
        $this->info("SQLite backup saved → storage/app/{$filename} ({$size} KB)");

        return $fullPath;
    }

    private function verifyBackup(string $fullPath, string $connection): void
    {
        clearstatcache(true, $fullPath);
        if (! is_file($fullPath) || filesize($fullPath) < 128) {
            throw new \RuntimeException("Backup verification failed: {$fullPath} is missing or unexpectedly small");
        }

        if ($connection === 'mysql') {
            $output = [];
            $exit = 0;
            exec('gzip -t ' . escapeshellarg($fullPath) . ' 2>&1', $output, $exit);
            if ($exit !== 0) {
                throw new \RuntimeException('Backup gzip verification failed: ' . implode("\n", $output));
            }
        }

        if ($connection === 'sqlite') {
            $restored = new \PDO('sqlite:'.$fullPath);
            if ($restored->query('PRAGMA quick_check')->fetchColumn() !== 'ok') {
                throw new \RuntimeException('SQLite backup integrity verification failed.');
            }
            $restored = null;
        }
        $this->line('Backup verification passed.');
    }

    private function writeChecksum(string $fullPath): string
    {
        $checksum = hash_file('sha256', $fullPath);
        if ($checksum === false) {
            throw new \RuntimeException("Unable to checksum backup {$fullPath}");
        }

        $checksumPath = $fullPath . '.sha256';
        if (file_put_contents($checksumPath, $checksum . '  ' . basename($fullPath) . PHP_EOL) === false) {
            throw new \RuntimeException('Unable to write backup checksum');
        }

        return $checksumPath;
    }

    private function mirrorBackup(string $fullPath, string $checksumPath): void
    {
        $mirror = trim((string) config('backup.mirror_path', ''));
        if ($mirror === '') {
            return;
        }

        $this->ensureDir($mirror);

        foreach ([$fullPath, $checksumPath] as $source) {
            $target = rtrim($mirror, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($source);
            if (realpath($source) === realpath($target)) {
                throw new \RuntimeException('Backup mirror must not point to the source file.');
            }
            $temporary = tempnam($mirror, '.vortex-backup-');
            if ($temporary === false) {
                throw new \RuntimeException('Unable to create temporary mirror file.');
            }
            try {
                if (! chmod($temporary, 0600) || ! copy($source, $temporary)
                    || ! chmod($temporary, 0600)) {
                    throw new \RuntimeException('Unable to write protected mirror file.');
                }
                $sourceHash = hash_file('sha256', $source);
                $mirrorHash = hash_file('sha256', $temporary);
                if ($sourceHash === false || $mirrorHash === false || ! hash_equals($sourceHash, $mirrorHash)) {
                    throw new \RuntimeException('Backup mirror checksum verification failed.');
                }
                if (! rename($temporary, $target)) {
                    throw new \RuntimeException('Unable to publish verified mirror file.');
                }
            } finally {
                if (is_file($temporary)) @unlink($temporary);
            }
        }

        $this->info("Backup mirrored → {$mirror}");
    }

    private function pruneOldBackups(int $days): void
    {
        if ($days <= 0) {
            return;
        }

        $dir = storage_path('app/backups');
        $cutoff = time() - ($days * 86400);
        $pruned = 0;

        $files = [];
        foreach (['sql.gz', 'sqlite', 'sql.gz.sha256', 'sqlite.sha256'] as $extension) {
            $files = array_merge($files, glob($dir.'/*.'.$extension) ?: []);
        }

        foreach ($files as $file) {
            if (is_file($file) && filemtime($file) < $cutoff) {
                unlink($file);
                $pruned++;
            }
        }

        if ($pruned > 0) {
            $this->line("Pruned {$pruned} backup file(s) older than {$days} days.");
        }
    }

    /** Keep only the newest N dumps (and their checksum files); the backup just made is always kept. */
    private function keepNewest(int $keep): void
    {
        if ($keep <= 0) {
            return;
        }

        $dumps = collect(array_merge(
            glob(storage_path('app/backups/*.sql.gz')) ?: [],
            glob(storage_path('app/backups/*.sqlite')) ?: [],
        ))
            ->filter(fn ($f) => is_file($f) && ! str_ends_with($f, '.sha256'))
            ->sortByDesc(fn ($f) => filemtime($f))->values();
        $removed = 0;
        foreach ($dumps->slice($keep) as $file) {
            @unlink($file);
            @unlink($file . '.sha256');
            $removed++;
        }

        if ($removed > 0) {
            $this->line("Kept the newest {$keep} backup(s); removed {$removed} older one(s).");
        }
    }

    private function ensureDir(string $path): void
    {
        if (! is_dir($path) && ! mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new \RuntimeException("Unable to create backup directory {$path}");
        }
    }
}
