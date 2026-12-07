<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

final class VerifyDatabaseBackup extends Command
{
    protected $signature = 'db:verify-backup {--max-age=30 : Maximum backup age in hours} {--verify-mirror : Verify the configured mirror copy of the latest local backup}';
    protected $description = 'Verify latest local database backup without restoring or modifying data';

    public function handle(): int
    {
        $files = array_merge(
            glob(storage_path('app/backups/*.sql.gz')) ?: [],
            glob(storage_path('app/backups/*.sqlite')) ?: [],
        );
        $files = array_values(array_filter($files, fn ($file) => is_file($file) && ! is_link($file)));
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $file = $files[0] ?? null;
        if ($file === null || ! is_readable($file) || filesize($file) < 128) {
            $this->error('No readable database backup found.');
            return self::FAILURE;
        }
        $this->line('Latest backup: '.basename($file));
        $this->line(sprintf('Backup size: %.2f MiB', filesize($file) / 1048576));
        $age = max(0, (time() - filemtime($file)) / 3600);
        $this->line(sprintf('Backup age: %.1f hours', $age));
        if ($age > max(1, (int) $this->option('max-age'))) {
            $this->error('Latest backup is overdue.');
            return self::FAILURE;
        }
        $sidecar = $file.'.sha256';
        $expected = is_readable($sidecar) ? (preg_split('/\\s+/', trim((string) file_get_contents($sidecar)))[0] ?? '') : '';
        $actual = hash_file('sha256', $file);
        if (! preg_match('/^[a-f0-9]{64}$/i', $expected) || $actual === false || ! hash_equals(strtolower($expected), $actual)) {
            $this->error('Backup checksum missing or mismatched.');
            return self::FAILURE;
        }
        $this->info('SHA-256 verification passed.');
        if (str_ends_with($file, '.gz')) {
            $process = new Process(['gzip', '-t', $file]);
            $process->setTimeout(300);
            try {
                $process->run();
            } catch (\Throwable $e) {
                $this->error('Compression verification could not complete.');
                return self::FAILURE;
            }
            if (! $process->isSuccessful()) {
                $this->error('Compression integrity verification failed.');
                return self::FAILURE;
            }
            $this->info('Compression integrity passed.');
        } elseif (str_ends_with($file, '.sqlite')) {
            try {
                $pdo = new \PDO('sqlite:'.$file, null, null, [
                    \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY,
                ]);
                $results = $pdo->query('PRAGMA quick_check')->fetchAll(\PDO::FETCH_COLUMN);
                $pdo = null;
                if ($results !== ['ok']) {
                    $this->error('SQLite backup integrity verification failed.');
                    return self::FAILURE;
                }
            } catch (\Throwable $e) {
                $this->error('SQLite backup could not be verified.');
                return self::FAILURE;
            }
            $this->info('SQLite integrity verification passed.');
        }
        if ($this->option('verify-mirror')) {
            $mirror = trim((string) config('backup.mirror_path', ''));
            if ($mirror === '') {
                $this->error('No backup mirror destination configured.');
                return self::FAILURE;
            }
            $target = rtrim($mirror, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.basename($file);
            $targetChecksum = $target.'.sha256';
            if (! is_file($target) || ! is_readable($target) || ! is_readable($targetChecksum)
                || realpath($target) === realpath($file)) {
                $this->error('Independent mirror file or checksum unavailable.');
                return self::FAILURE;
            }
            $localStat = @stat($file);
            $mirrorStat = @stat($target);
            if ($localStat === false || $mirrorStat === false
                || ($localStat['dev'] === $mirrorStat['dev'] && $localStat['ino'] === $mirrorStat['ino'])) {
                $this->error('Mirror is not an independently stored file (or file metadata unavailable).');
                return self::FAILURE;
            }
            if ($localStat['dev'] === $mirrorStat['dev']) {
                $this->warn('Mirror shares the local filesystem; this does not establish off-server recovery.');
            }
            $mirrorHash = hash_file('sha256', $target);
            $mirrorExpected = preg_split('/\s+/', trim((string) file_get_contents($targetChecksum)))[0] ?? '';
            if ($mirrorHash === false || ! hash_equals($actual, $mirrorHash)
                || ! hash_equals($actual, strtolower($mirrorExpected))) {
                $this->error('Mirror backup integrity mismatch.');
                return self::FAILURE;
            }
            $this->info('Mirror file and checksum match the local backup.');
        }
        $this->warn('File integrity only. An isolated restore and physical off-server storage must be verified separately.');
        return self::SUCCESS;
    }
}
