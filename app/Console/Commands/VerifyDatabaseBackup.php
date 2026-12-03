<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

final class VerifyDatabaseBackup extends Command
{
    protected $signature = 'db:verify-backup {--max-age=30 : Maximum backup age in hours}';
    protected $description = 'Verify latest local database backup without restoring or modifying data';

    public function handle(): int
    {
        $files = glob(storage_path('app/backups/*.{sql.gz,sqlite}'), GLOB_BRACE) ?: [];
        $files = array_values(array_filter($files, fn ($file) => is_file($file) && ! is_link($file)));
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $file = $files[0] ?? null;
        if ($file === null || ! is_readable($file) || filesize($file) < 128) {
            $this->error('No readable database backup found.');
            return self::FAILURE;
        }
        $this->line('Latest backup: '.basename($file));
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
        }
        $this->warn('Local file integrity only. An isolated restore and off-server copy must be verified separately.');
        return self::SUCCESS;
    }
}
