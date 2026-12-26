<?php

namespace App\Console\Commands;

use App\FileHub\FileHubBackupLocation;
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

        // Every invocation, including a manual run, must own the destination
        // lock before writing shared .part files or pruning metadata. Never
        // unlink the lock file: another process may already have opened it.
        $lock = @fopen($root.'/.file-hub-backup.lock', 'c');
        if (! is_resource($lock)) {
            $this->error('Could not open the File Hub backup lock.');

            return self::FAILURE;
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                $this->error('Another File Hub backup is running, or the backup lock is unavailable.');

                return self::FAILURE;
            }

            return $this->backup($source, $root);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function backup(\Illuminate\Contracts\Filesystem\Filesystem $source, string $root): int
    {
        // Capture one database point-in-time first. Copy the exact version
        // list in it, then publish those same metadata bytes. No DB read
        // transaction remains open during potentially slow filesystem I/O.
        $data = $this->captureSnapshot();
        $copied = $skipped = 0;
        $missing = [];
        $unverified = 0;
        foreach ($data['tables']['file_hub_versions'] as $row) {
            $v = (object) $row;
            if (! $v->checksum) $unverified++;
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
            $part = $target.'.part';
            $in = $out = null;
            try {
                $in = $source->readStream($v->path);
                $out = @fopen($part, 'wb');
                if (! is_resource($in) || ! is_resource($out)
                    || stream_copy_to_stream($in, $out) === false) {
                    $missing[] = $v->id;
                    continue;
                }
                fclose($out);
                $out = null;
                if (($v->checksum && hash_file('sha256', $part) !== $v->checksum)
                    || ! @rename($part, $target)) {
                    $missing[] = $v->id;
                    continue;
                }
                $copied++;
            } finally {
                if (is_resource($in)) fclose($in);
                if (is_resource($out)) fclose($out);
                if (is_file($part)) @unlink($part);
            }
        }

        if ($unverified) {
            $this->warn("{$unverified} file version(s) lack a recorded checksum; their backup copies cannot be hash-verified.");
        }
        if ($missing) {
            $this->error(count($missing).' stored file(s) were missing or could not be verified/copied (version ids: '.implode(', ', array_slice($missing, 0, 20)).'). No metadata snapshot published or pruned. Run file-hub:verify.');

            return self::FAILURE;
        }

        $snapshot = $this->writeSnapshot($root, $data);
        $pruned = $this->prune($root, (int) $this->option('prune'));

        $this->info("Copied {$copied} new file(s), {$skipped} already backed up. Metadata saved to ".basename($snapshot).($pruned ? ", {$pruned} old snapshot(s) removed." : '.'));

        return self::SUCCESS;
    }

    private function captureSnapshot(): array
    {
        $db = DB::connection();
        if ($db->getDriverName() === 'mysql') {
            if ($db->transactionLevel() === 0) {
                // Apply only to the next transaction, not later users of
                // this connection. Consistent reads require InnoDB.
                $tables = $db->table('information_schema.tables')
                    ->where('table_schema', $db->getDatabaseName())
                    ->whereIn('table_name', self::TABLES)->where('engine', 'InnoDB')->count();
                if ($tables !== count(self::TABLES)) {
                    throw new \RuntimeException('File Hub snapshot requires InnoDB tables.');
                }
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            } else {
                // RefreshDatabase tests own an outer transaction. In normal
                // CLI execution there is no outer transaction; refuse an
                // unsupported nested context rather than assume consistency.
                $isolation = $db->selectOne('SELECT @@session.transaction_isolation AS isolation_level')->isolation_level;
                if (! app()->environment('testing') || $isolation !== 'REPEATABLE-READ') {
                    throw new \RuntimeException('Cannot capture File Hub metadata inside an existing MySQL transaction.');
                }
            }
        } elseif ($db->getDriverName() === 'sqlite') {
            if ((int) $db->selectOne('PRAGMA read_uncommitted')->read_uncommitted !== 0) {
                throw new \RuntimeException('File Hub snapshot requires committed SQLite reads.');
            }
        } else {
            throw new \RuntimeException('File Hub snapshot isolation is not supported on this database driver.');
        }

        return $db->transaction(function () use ($db) {
            $data = ['created_at' => now()->toIso8601String(), 'tables' => []];
            foreach (self::TABLES as $table) {
                $data['tables'][$table] = $db->table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
            }

            return $data;
        });
    }

    private function writeSnapshot(string $root, array $data): string
    {
        @mkdir($root.'/metadata', 0750, true);
        $path = $root.'/metadata/file-hub-'.now()->format('Ymd-His').'.json.gz';
        $encoded = gzencode(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 6);
        $part = $path.'.part';
        try {
            if ($encoded === false || @file_put_contents($part, $encoded) !== strlen($encoded)
                || ! @rename($part, $path)) {
                throw new \RuntimeException('Could not publish the File Hub metadata snapshot.');
            }
        } finally {
            if (is_file($part)) @unlink($part);
        }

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
