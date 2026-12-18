<?php

namespace Tests\Feature\FileHub;

use App\FileHub\FileHubBackupLocation;
use App\Models\FileHubVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_backup_paths_cannot_escape_the_backup_folder(): void
    {
        $this->assertSame($this->backupDir.'/files/etc/passwd', FileHubBackupLocation::fileFor('../../etc/passwd'));
    }
}
