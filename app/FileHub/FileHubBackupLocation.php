<?php

namespace App\FileHub;

/** Where file-hub:backup keeps its copies. Paths from the database are never trusted to stay inside it. */
final class FileHubBackupLocation
{
    public static function root(): string
    {
        $configured = trim((string) config('filehub.backup_path', ''));

        return rtrim($configured !== '' ? $configured : storage_path('app/backups/file-hub'), '/');
    }

    public static function fileFor(string $storedPath): string
    {
        $parts = array_values(array_filter(explode('/', str_replace('\\', '/', $storedPath)), fn ($p) => $p !== '' && $p !== '.' && $p !== '..'));

        return self::root().'/files/'.implode('/', $parts);
    }
}
