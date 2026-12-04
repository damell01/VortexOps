<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class VerifyDatabaseBackupTest extends TestCase
{
    private string $originalStorage;
    private string $temporaryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStorage = storage_path();
        $this->temporaryStorage = sys_get_temp_dir().'/vortex-backup-test-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->temporaryStorage.'/app/backups');
        $this->app->useStoragePath($this->temporaryStorage);
    }

    protected function tearDown(): void
    {
        $this->app->useStoragePath($this->originalStorage);
        File::deleteDirectory($this->temporaryStorage);
        parent::tearDown();
    }

    private function fixture(): string
    {
        $file = storage_path('app/backups/test.sql.gz');
        file_put_contents($file, gzencode(bin2hex(random_bytes(512))));
        file_put_contents($file.'.sha256', hash_file('sha256', $file).'  '.basename($file).PHP_EOL);
        return $file;
    }

    public function test_valid_backup_passes(): void
    {
        $this->fixture();
        $this->artisan('db:verify-backup')->expectsOutputToContain('SHA-256 verification passed.')->assertSuccessful();
    }

    public function test_missing_backup_fails(): void
    {
        $this->artisan('db:verify-backup')->assertExitCode(1);
    }

    public function test_modified_backup_fails(): void
    {
        $file = $this->fixture();
        file_put_contents($file, 'changed', FILE_APPEND);
        $this->artisan('db:verify-backup')->expectsOutputToContain('Backup checksum missing or mismatched.')->assertExitCode(1);
    }

    public function test_stale_backup_fails(): void
    {
        $file = $this->fixture();
        touch($file, time() - 31 * 3600);
        clearstatcache(true, $file);
        $this->artisan('db:verify-backup')->expectsOutputToContain('Latest backup is overdue.')->assertExitCode(1);
    }

    public function test_invalid_gzip_with_valid_checksum_fails(): void
    {
        $file = $this->fixture();
        file_put_contents($file, str_repeat('not gzip', 100));
        file_put_contents($file.'.sha256', hash_file('sha256', $file).'  '.basename($file).PHP_EOL);
        $this->artisan('db:verify-backup')->expectsOutputToContain('Compression integrity verification failed.')->assertExitCode(1);
    }
}
