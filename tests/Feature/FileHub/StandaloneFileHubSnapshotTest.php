<?php

namespace Tests\Feature\FileHub;

use App\Console\Commands\FileHubBackup;
use App\FileHub\FileHubBackupLocation;
use App\Models\FileHubDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Temporary QA exercise; never merge or run on an existing database. */
class StandaloneFileHubSnapshotTest extends TestCase
{
    use FileHubTestHelpers;

    public function test_standalone_snapshot_preserves_point_in_time_across_committed_upload(): void
    {
        $db = DB::connection();
        $config = config('database.connections.mysql');
        if (getenv('GITHUB_ACTIONS') !== 'true' || $db->getDriverName() !== 'mysql'
            || (string) ($config['port'] ?? '') !== '3306' || ($config['password'] ?? '') !== 'secret') {
            throw new \RuntimeException('Run this only on the dedicated empty GitHub Actions MySQL fixture.');
        }
        $identity = $db->selectOne('SELECT DATABASE() AS db_name, CURRENT_USER() AS user_name');
        $this->assertSame('vortexops_test', $identity->db_name);
        $this->assertStringStartsWith('vortexops@', $identity->user_name);
        $this->assertSame(0, (int) $db->table('information_schema.tables')->where('table_schema', 'vortexops_test')->count());
        $this->artisan('migrate')->assertSuccessful();
        foreach (FileHubBackup::TABLES as $table) $this->assertSame(0, $db->table($table)->count());
        $this->setUpFileHub();

        $backupDir = sys_get_temp_dir().'/file-hub-standalone-'.bin2hex(random_bytes(8));
        config(['filehub.backup_path' => $backupDir]);
        $doc = $this->file($this->folder('Standalone synthetic folder'), 'guide.txt', 'first');
        $first = $doc->currentVersion;
        $this->assertSame(0, $db->transactionLevel());
        // A genuine READ COMMITTED session forces the command to set its next
        // transaction to repeatable read rather than relying on server defaults.
        $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        config(['database.connections.snapshot_writer' => $config]);
        $writer = DB::connection('snapshot_writer');
        $this->assertNotSame((int) $db->selectOne('SELECT CONNECTION_ID() AS id')->id, (int) $writer->selectOne('SELECT CONNECTION_ID() AS id')->id);
        $late = null;
        $interleaved = false;
        $db->listen(function (QueryExecuted $event) use ($db, $writer, $doc, &$late, &$interleaved) {
            if ($interleaved || $event->connection !== $db || ! str_contains($event->sql, 'select * from `file_hub_folders`')) return;
            $interleaved = true;
            $this->assertSame(1, $db->transactionLevel());
            $this->assertSame(0, $writer->transactionLevel());
            DB::setDefaultConnection('snapshot_writer');
            try {
                $late = $this->hub->replaceVersion($this->owner, FileHubDocument::findOrFail($doc->id), UploadedFile::fake()->createWithContent('guide.txt', 'late'));
                $this->assertSame(0, $writer->transactionLevel());
                $this->assertSame($late->id, (int) $writer->table('file_hub_documents')->where('id', $doc->id)->value('current_version_id'));
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        try {
            $this->artisan('file-hub:backup --prune=0')->assertSuccessful();
            $this->assertTrue($interleaved);
            $this->assertNotNull($late);
            $this->assertSame(0, $db->transactionLevel());
            $this->assertSame('READ-COMMITTED', $db->selectOne('SELECT @@session.transaction_isolation AS level')->level);
            $this->assertSame($late->id, (int) $db->table('file_hub_documents')->where('id', $doc->id)->value('current_version_id'));
            $paths = glob($backupDir.'/metadata/file-hub-*.json.gz');
            $this->assertCount(1, $paths);
            $old = json_decode(gzdecode(file_get_contents($paths[0])), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([$first->id], array_column($old['tables']['file_hub_versions'], 'id'));
            $this->assertSame($first->id, $old['tables']['file_hub_documents'][0]['current_version_id']);
            $this->assertSame($first->checksum, hash_file('sha256', FileHubBackupLocation::fileFor($first->path)));
            $this->assertFileDoesNotExist(FileHubBackupLocation::fileFor($late->path));
            $this->travel(1)->seconds();
            $this->artisan('file-hub:backup --prune=0')->assertSuccessful();
            $paths = glob($backupDir.'/metadata/file-hub-*.json.gz');
            sort($paths);
            $this->assertCount(2, $paths);
            $new = json_decode(gzdecode(file_get_contents($paths[1])), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([$first->id, $late->id], array_column($new['tables']['file_hub_versions'], 'id'));
            $this->assertSame($late->id, $new['tables']['file_hub_documents'][0]['current_version_id']);
            foreach ($new['tables']['file_hub_versions'] as $version) {
                $this->assertSame($version['checksum'], hash_file('sha256', FileHubBackupLocation::fileFor($version['path'])));
            }
            $this->artisan('file-hub:verify --backup')->assertSuccessful();
        } finally {
            DB::setDefaultConnection('mysql');
            DB::purge('snapshot_writer');
            File::deleteDirectory($backupDir);
        }
    }
}
