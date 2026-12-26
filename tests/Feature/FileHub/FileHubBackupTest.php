<?php

namespace Tests\Feature\FileHub;

use App\Console\Commands\FileHubBackup;
use App\FileHub\FileHubAccess;
use App\FileHub\FileHubBackupLocation;
use App\Models\FileHubDocument;
use App\Models\FileHubVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FileHubBackupTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
        $this->backupDir = sys_get_temp_dir().'/file-hub-backup-test-'.bin2hex(random_bytes(4));
        config(['filehub.backup_path' => $this->backupDir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->backupDir);
        parent::tearDown();
    }

    public function test_backup_copies_files_and_metadata_and_verify_checks_them(): void
    {
        $company = $this->folder('Company');
        $doc = $this->file($company, 'notes.txt', 'hello');
        $path = (string) FileHubVersion::where('document_id', $doc->id)->value('path');

        $this->artisan('file-hub:backup')->assertSuccessful();
        $this->assertSame('hello', file_get_contents(FileHubBackupLocation::fileFor($path)));
        $snapshots = glob($this->backupDir.'/metadata/file-hub-*.json.gz');
        $this->assertCount(1, $snapshots);
        $data = json_decode(gzdecode(file_get_contents($snapshots[0])), true);
        $this->assertSame('notes.txt', $data['tables']['file_hub_documents'][0]['name']);

        $this->artisan('file-hub:verify --backup')->assertSuccessful();

        // A changed or missing file is reported, never silently passed.
        Storage::disk('file_hub')->put($path, 'tampered');
        $this->artisan('file-hub:verify')->assertFailed();
        Storage::disk('file_hub')->delete($path);
        $this->artisan('file-hub:verify')->assertFailed();
        $this->artisan('file-hub:backup')->assertFailed();
    }

    public function test_changed_source_cannot_publish_a_new_snapshot_or_prune_old_ones(): void
    {
        $company = $this->folder('Recovery fixture');
        $first = $this->file($company, 'first.txt', 'intact');
        $this->artisan('file-hub:backup')->assertSuccessful();
        $snapshots = glob($this->backupDir.'/metadata/file-hub-*.json.gz');
        $this->assertCount(1, $snapshots);
        $old = $snapshots[0];
        touch($old, now()->subDays(31)->getTimestamp());
        $oldBytes = file_get_contents($old);

        $doc = $this->file($company, 'second.txt', 'expected');
        $path = $doc->currentVersion->path;
        Storage::disk('file_hub')->put($path, 'tampered');
        $this->travel(1)->seconds();
        $this->artisan('file-hub:backup')->assertFailed();
        $this->assertFileDoesNotExist(FileHubBackupLocation::fileFor($path));
        $this->assertFileDoesNotExist(FileHubBackupLocation::fileFor($path).'.part');
        $this->assertSame([$old], glob($this->backupDir.'/metadata/file-hub-*.json.gz'));
        $this->assertSame($oldBytes, file_get_contents($old));
        $this->assertSame('intact', file_get_contents(FileHubBackupLocation::fileFor($first->currentVersion->path)));
    }

    public function test_synthetic_metadata_and_bytes_recover_version_history_and_permissions(): void
    {
        // TestCase's database guard and RefreshDatabase require an isolated
        // fixture. Never use this test as a production restore procedure.
        foreach (FileHubBackup::TABLES as $table) $this->assertSame(0, DB::table($table)->count());
        $company = $this->folder('Recovery fixture');
        $this->grant($company, ['streamer' => ['view' => true]]);
        $doc = $this->file($company, 'guide.txt', 'first version');
        $this->hub->replaceVersion($this->owner, $doc->fresh(), UploadedFile::fake()->createWithContent('guide.txt', 'second version'));
        $doc->refresh();
        $this->hub->setPermissions($this->owner, $doc, false,
            [$this->roleId('streamer') => ['view' => true]],
            [$this->accounting->id => ['view' => true, 'download' => true]]);
        FileHubAccess::flush();

        $this->artisan('file-hub:backup')->assertSuccessful();
        $snapshots = glob($this->backupDir.'/metadata/file-hub-*.json.gz');
        $this->assertCount(1, $snapshots);
        $data = json_decode(gzdecode(file_get_contents($snapshots[0])), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(FileHubBackup::TABLES, array_keys($data['tables']));
        $this->assertCount(2, $data['tables']['file_hub_versions']);
        $this->assertCount(1, $data['tables']['file_hub_document_permissions']);
        $this->assertCount(1, $data['tables']['file_hub_document_user_permissions']);

        // Erase only the just-created test fixture (all File Hub tables
        // were empty above), then reinsert its snapshot with FK checks on.
        foreach (array_reverse(FileHubBackup::TABLES) as $table) DB::table($table)->delete();
        Storage::fake('file_hub');
        foreach ($data['tables'] as $table => $rows) {
            foreach ($rows as $row) DB::table($table)->insert($row);
        }
        foreach ($data['tables']['file_hub_versions'] as $version) {
            $bytes = file_get_contents(FileHubBackupLocation::fileFor($version['path']));
            $this->assertSame($version['checksum'], hash('sha256', $bytes));
            Storage::disk('file_hub')->put($version['path'], $bytes);
        }

        FileHubAccess::flush();
        $restored = FileHubDocument::findOrFail($doc->id);
        $this->assertSame($doc->current_version_id, $restored->current_version_id);
        $this->assertSame(['first version', 'second version'], $restored->versions()->reorder('version_number')->get()
            ->map(fn ($version) => Storage::disk('file_hub')->get($version->path))->all());
        $this->assertTrue(FileHubAccess::for($this->streamer)->document($restored)->view);
        $this->assertFalse(FileHubAccess::for($this->streamer)->document($restored)->download);
        $this->assertTrue(FileHubAccess::for($this->accounting)->document($restored)->download);
        $this->assertFalse($this->sees($this->fulfillment, $restored));
        $this->artisan('file-hub:verify --backup')->assertSuccessful();
    }

    public function test_legacy_version_without_checksum_is_copied_but_not_declared_verified(): void
    {
        $doc = $this->file($this->folder('Legacy fixture'), 'legacy.txt', 'legacy contents');
        $version = $doc->currentVersion;
        $version->forceFill(['checksum' => null])->save();
        $target = FileHubBackupLocation::fileFor($version->path);
        $this->artisan('file-hub:backup')->expectsOutput('1 file version(s) lack a recorded checksum; their backup copies cannot be hash-verified.')->assertSuccessful();
        $this->assertSame('legacy contents', file_get_contents($target));
        $this->artisan('file-hub:verify --backup')->assertFailed();
        $this->assertNull($version->fresh()->checksum);
        $this->assertSame('legacy contents', file_get_contents($target));
    }

    public function test_manual_backup_cannot_overlap_a_held_destination_lock(): void
    {
        $first = $this->file($this->folder('Lock fixture'), 'existing.txt', 'original');
        $this->artisan('file-hub:backup')->assertSuccessful();
        $snapshots = glob($this->backupDir.'/metadata/file-hub-*.json.gz');
        $this->assertCount(1, $snapshots);
        touch($snapshots[0], now()->subDays(31)->getTimestamp());
        $metadata = file_get_contents($snapshots[0]);
        $second = $this->file($this->folder('Pending fixture'), 'pending.txt', 'pending bytes');
        $target = FileHubBackupLocation::fileFor($second->currentVersion->path);
        $lockPath = $this->backupDir.'/.file-hub-backup.lock';
        $lock = fopen($lockPath, 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $this->travel(1)->seconds();
            $this->artisan('file-hub:backup')->expectsOutput('Another File Hub backup is running, or the backup lock is unavailable.')->assertFailed();
            $this->assertSame($snapshots, glob($this->backupDir.'/metadata/file-hub-*.json.gz'));
            $this->assertSame($metadata, file_get_contents($snapshots[0]));
            $this->assertSame('original', file_get_contents(FileHubBackupLocation::fileFor($first->currentVersion->path)));
            $this->assertFileDoesNotExist($target);
            $this->assertFileDoesNotExist($target.'.part');
            $this->assertFileExists($lockPath);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->artisan('file-hub:backup')->assertSuccessful();
        $this->assertSame('pending bytes', file_get_contents($target));
        $this->assertFileExists($lockPath);
    }

    public function test_replacement_during_copy_is_excluded_until_next_snapshot(): void
    {
        $doc = $this->file($this->folder('Snapshot fixture'), 'guide.txt', 'first');
        $first = $doc->currentVersion;
        $disk = Storage::disk('file_hub');
        // Interleave a genuine upload at the first source existence check,
        // after the command has captured metadata. The test-owned database
        // transaction stays open, but the capture's savepoint must be closed.
        $transactionLevel = DB::transactionLevel();
        $late = null;
        $proxy = \Mockery::mock($disk);
        $proxy->shouldReceive('exists')->once()->with($first->path)->andReturnUsing(function () use ($disk, $doc, $first, $transactionLevel, &$late) {
            $this->assertSame($transactionLevel, DB::transactionLevel());
            // Upload through the real disk; restore the proxy before returning.
            Storage::set('file_hub', $disk);
            $late = $this->hub->replaceVersion($this->owner, $doc->fresh(), UploadedFile::fake()->createWithContent('guide.txt', 'late'));
            return $disk->exists($first->path);
        });
        $proxy->shouldReceive('readStream')->once()->with($first->path)->andReturnUsing(fn () => $disk->readStream($first->path));
        Storage::set('file_hub', $proxy);
        try {
            $this->artisan('file-hub:backup')->assertSuccessful();
        } finally {
            Storage::set('file_hub', $disk);
        }
        $this->assertNotNull($late);
        $snapshots = glob($this->backupDir.'/metadata/file-hub-*.json.gz');
        $this->assertCount(1, $snapshots);
        $data = json_decode(gzdecode(file_get_contents($snapshots[0])), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([$first->id], array_column($data['tables']['file_hub_versions'], 'id'));
        $this->assertSame($first->id, $data['tables']['file_hub_documents'][0]['current_version_id']);
        $this->assertSame('first', file_get_contents(FileHubBackupLocation::fileFor($first->path)));
        $this->assertFileDoesNotExist(FileHubBackupLocation::fileFor($late->path));

        $this->travel(1)->seconds();
        $this->artisan('file-hub:backup')->assertSuccessful();
        $snapshots = glob($this->backupDir.'/metadata/file-hub-*.json.gz');
        sort($snapshots);
        $this->assertCount(2, $snapshots);
        $data = json_decode(gzdecode(file_get_contents($snapshots[1])), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([$first->id, $late->id], array_column($data['tables']['file_hub_versions'], 'id'));
        $this->assertSame($late->id, $data['tables']['file_hub_documents'][0]['current_version_id']);
        foreach ($data['tables']['file_hub_versions'] as $version) {
            $this->assertSame($version['checksum'], hash_file('sha256', FileHubBackupLocation::fileFor($version['path'])));
        }
    }

    public function test_backup_paths_cannot_escape_the_backup_folder(): void
    {
        $this->assertSame($this->backupDir.'/files/etc/passwd', FileHubBackupLocation::fileFor('../../etc/passwd'));
    }
}
