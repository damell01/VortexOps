<?php

namespace App\Console\Commands;

use App\FileHub\FileHubBackupLocation;
use App\Models\FileHubVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Checks that every File Hub version's file is present and unchanged, and optionally its backup copy. */
class FileHubVerify extends Command
{
    protected $signature = 'file-hub:verify {--backup : Also check the backup copies}';

    protected $description = 'Check File Hub files against their stored checksums';

    public function handle(): int
    {
        $disk = Storage::disk('file_hub');
        $checkBackup = (bool) $this->option('backup');
        $problems = [];
        $checked = 0;

        FileHubVersion::query()->select(['id', 'document_id', 'path', 'checksum'])->orderBy('id')->chunkById(500, function ($versions) use ($disk, $checkBackup, &$problems, &$checked) {
            foreach ($versions as $v) {
                $checked++;
                if (! $v->checksum) {
                    $problems[] = [$v->document_id, $v->id, 'checksum missing; contents unverified'];
                }
                if (! $disk->exists($v->path)) {
                    $problems[] = [$v->document_id, $v->id, 'stored file missing'];
                } elseif ($v->checksum && hash_file('sha256', $disk->path($v->path)) !== $v->checksum) {
                    $problems[] = [$v->document_id, $v->id, 'stored file changed'];
                }

                if ($checkBackup) {
                    $copy = FileHubBackupLocation::fileFor($v->path);
                    if (! is_file($copy)) {
                        $problems[] = [$v->document_id, $v->id, 'backup copy missing'];
                    } elseif ($v->checksum && hash_file('sha256', $copy) !== $v->checksum) {
                        $problems[] = [$v->document_id, $v->id, 'backup copy changed'];
                    }
                }
            }
        });

        if ($problems) {
            $this->table(['Document', 'Version', 'Problem'], array_slice($problems, 0, 200));
            $this->error(count($problems).' problem(s) in '.$checked.' file version(s).');

            return self::FAILURE;
        }

        $this->info("All {$checked} file version(s) are present and unchanged".($checkBackup ? ', backups included.' : '.'));

        return self::SUCCESS;
    }
}
