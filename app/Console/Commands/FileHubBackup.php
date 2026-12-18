<?php

namespace App\Console\Commands;

use App\FileHub\FileHubBackupLocation;
use App\Models\FileHubVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Copies every stored File Hub file into the backup folder and writes a
 * snapshot of the File Hub tables next to it, so files and their metadata
 * can be restored together. Stored files never change once written (each
 * version gets its own random name), so only new files are copied.
 */
class FileHubBackup extends Command
{
    protected $signature = 'file-hub:backup
                            {--prune=30 : Delete metadata snapshots older than this many days (0 = keep all)}';

    protected $description = 'Back up File Hub files and their metadata';

    /** Tables in the snapshot. Users, roles and the activity log are covered by db:backup. */
    public const TABLES = [
        'file_hub_folders', 'file_hub_documents', 'file_hub_versions', 'file_hub_folder_permissions',
        'file_hub_document_permissions', 'file_hub_folder_user_permissions', 'file_hub_document_user_permissions', 'file_hub_favorites', 'file_hub_recent_views', 'file_hub_shares',
    ];

    public function handle(): int
    {
        $source = Storage::disk('file_hub');
        $root = FileHubBackupLocation::root();
        if (! is_dir($root.'/files') && ! @mkdir($root.'/files', 0750, true) && ! is_dir($root.'/files')) {
            $this->error('Could not create the backup folder.');

            return self::FAILURE;
        }

        $copied = $skipped = 0;
        $missing = [];
        FileHubVersion::query()->select(['id', 'path', 'checksum'])->orderBy('id')->chunkById(500, function ($versions) use ($source, $root, &$copied, &$skipped, &$missing) {
            foreach ($versions as $v) {
                $target = FileHubBackupLocation::fileFor($v->path);
                if (! $source->exists($v->path)) {
                    $missing[] = $v->id;
                    continue;
                }
                if (is_file($target) && (! $v->checksum || hash_file('sha256', $target) === $v->checksum)) {
                    $skipped++;
                    continue;
                }
                @mkdir(dirname($target), 0750, true);
                $in = $source->readStream($v->path);
                $out = fopen($target.'.part', 'wb');
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                rename($target.'.part', $target);
                $copied++;
            }
        });

        $snapshot = $this->writeSnapshot($root);
        $pruned = $this->prune($root, (int) $this->option('prune'));

        $this->info("Copied {$copied} new file(s), {$skipped} already backed up. Metadata saved to ".basename($snapshot).($pruned ? ", {$pruned} old snapshot(s) removed." : '.'));
        if ($missing) {
            $this->error(count($missing).' stored file(s) were missing and could not be backed up (version ids: '.implode(', ', array_slice($missing, 0, 20)).'). Run file-hub:verify.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function writeSnapshot(string $root): string
    {
        @mkdir($root.'/metadata', 0750, true);
        $data = ['created_at' => now()->toIso8601String(), 'tables' => []];
        foreach (self::TABLES as $table) {
            $data['tables'][$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }
        $path = $root.'/metadata/file-hub-'.now()->format('Ymd-His').'.json.gz';
        file_put_contents($path, gzencode(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 6));

        return $path;
    }

    private function prune(string $root, int $days): int
    {
        if ($days <= 0) return 0;
        $removed = 0;
        foreach (glob($root.'/metadata/file-hub-*.json.gz') ?: [] as $file) {
            if (filemtime($file) < now()->subDays($days)->getTimestamp()) {
                @unlink($file) && $removed++;
            }
        }

        return $removed;
    }
}
