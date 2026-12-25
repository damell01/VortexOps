<?php

namespace App\FileHub;

/** What kind of file an extension is, how to label it and whether it previews. */
final class FileTypes
{
    private const KINDS = [
        'pdf' => ['pdf'],
        'spreadsheet' => ['xls', 'xlsx', 'ods'],
        'csv' => ['csv', 'tsv'],
        'word' => ['doc', 'docx', 'rtf', 'odt'],
        'presentation' => ['ppt', 'pptx', 'odp'],
        'image' => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'heic', 'bmp', 'svg'],
        'text' => ['txt', 'md', 'log', 'json'],
        'archive' => ['zip'],
        'media' => ['mp4', 'mov', 'mp3', 'm4a', 'wav'],
    ];

    private const LABELS = [
        'pdf' => 'PDF', 'spreadsheet' => 'Excel', 'csv' => 'CSV', 'word' => 'Word', 'presentation' => 'Slides',
        'image' => 'Image', 'text' => 'Text', 'archive' => 'Zip', 'media' => 'Media', 'other' => 'File',
    ];

    private const ICONS = [
        'pdf' => 'heroicon-o-document-text', 'spreadsheet' => 'heroicon-o-table-cells', 'csv' => 'heroicon-o-table-cells',
        'word' => 'heroicon-o-document', 'presentation' => 'heroicon-o-presentation-chart-bar', 'image' => 'heroicon-o-photo',
        'text' => 'heroicon-o-document-text', 'archive' => 'heroicon-o-archive-box', 'media' => 'heroicon-o-film', 'other' => 'heroicon-o-document',
    ];

    /** Rendered inside the app. Everything else is download-only. */
    private const PREVIEWABLE = ['pdf', 'spreadsheet', 'csv', 'word', 'image', 'text'];

    /** Image types a browser shows safely. SVG can carry script, so it is never shown inline. */
    public const INLINE_IMAGES = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp'];

    /** Expected MIME families per extension, checked against what the file's bytes say. */
    private const MIME_PREFIXES = [
        'pdf' => ['application/pdf'],
        'png' => ['image/png'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'gif' => ['image/gif'],
        'webp' => ['image/webp'], 'bmp' => ['image/bmp', 'image/x-ms-bmp'], 'heic' => ['image/heic', 'image/heif', 'application/octet-stream'],
        'svg' => ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'],
        'docx' => ['application/vnd.openxmlformats-officedocument', 'application/zip', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument', 'application/zip', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument', 'application/zip', 'application/octet-stream'],
        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'],
        'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'],
        'odt' => ['application/vnd.oasis.opendocument', 'application/zip'], 'ods' => ['application/vnd.oasis.opendocument', 'application/zip'],
        'odp' => ['application/vnd.oasis.opendocument', 'application/zip'],
        'rtf' => ['text/rtf', 'application/rtf', 'text/plain'],
        'csv' => ['text/', 'application/csv', 'application/octet-stream'], 'tsv' => ['text/', 'application/octet-stream'],
        'txt' => ['text/', 'application/octet-stream', 'inode/x-empty'], 'md' => ['text/', 'inode/x-empty'], 'log' => ['text/', 'inode/x-empty'],
        'json' => ['application/json', 'text/'],
        'zip' => ['application/zip', 'application/x-zip'],
        'mp4' => ['video/mp4'], 'mov' => ['video/quicktime'], 'mp3' => ['audio/mpeg'], 'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
    ];

    /** MIME types that are never accepted, whatever the extension claims. */
    private const FORBIDDEN_MIME = [
        'application/x-php', 'text/x-php', 'application/x-httpd-php', 'application/x-executable', 'application/x-sharedlib',
        'application/x-dosexec', 'application/x-msdownload', 'application/x-sh', 'text/x-shellscript', 'text/html', 'application/x-mach-binary',
        'application/java-archive', 'application/x-elf',
    ];

    public static function kind(?string $extension): string
    {
        $ext = strtolower((string) $extension);
        foreach (self::KINDS as $kind => $exts) {
            if (in_array($ext, $exts, true)) return $kind;
        }
        return 'other';
    }

    public static function label(?string $extension): string { return self::LABELS[self::kind($extension)]; }

    public static function icon(?string $extension): string { return self::ICONS[self::kind($extension)]; }

    public static function previewable(?string $extension): bool
    {
        $ext = strtolower((string) $extension);
        if (self::kind($ext) === 'image') return in_array($ext, self::INLINE_IMAGES, true);
        if (in_array($ext, ['doc', 'rtf', 'odt'], true)) return false; // only .docx is parsed
        return in_array(self::kind($ext), self::PREVIEWABLE, true);
    }

    /** @return array<string, string> kind => label, for the type filter */
    public static function filterOptions(): array
    {
        return ['pdf' => 'PDF', 'word' => 'Word', 'spreadsheet' => 'Excel', 'csv' => 'CSV', 'presentation' => 'Slides', 'image' => 'Images', 'text' => 'Text', 'other' => 'Other'];
    }

    /** @return list<string> */
    public static function extensionsFor(string $kind): array { return self::KINDS[$kind] ?? []; }

    public static function allowedExtension(?string $extension): bool
    {
        return in_array(strtolower((string) $extension), array_map('strtolower', config('filehub.allowed_extensions', [])), true);
    }

    /** Does the file's sniffed MIME type fit its extension? */
    public static function mimeMatches(string $extension, ?string $sniffed): bool
    {
        $sniffed = strtolower((string) $sniffed);
        if ($sniffed === '' || in_array($sniffed, self::FORBIDDEN_MIME, true)) return false;
        foreach (self::MIME_PREFIXES[strtolower($extension)] ?? [] as $prefix) {
            if (str_starts_with($sniffed, strtolower($prefix))) return true;
        }
        return false;
    }

    /** The MIME type to send for a stored file: from its extension, never from the upload's claim. */
    public static function serveMime(?string $extension): string
    {
        return match (strtolower((string) $extension)) {
            'pdf' => 'application/pdf',
            'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp',
            'txt', 'md', 'log' => 'text/plain; charset=UTF-8',
            'csv' => 'text/csv; charset=UTF-8',
            'json' => 'application/json',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint',
            'zip' => 'application/zip',
            'mp4' => 'video/mp4', 'mp3' => 'audio/mpeg',
            default => 'application/octet-stream',
        };
    }

    public static function humanSize(int $bytes): string
    {
        if ($bytes < 1024) return $bytes . ' B';
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        foreach ($units as $unit) {
            if ($value < 1024 || $unit === 'TB') return ($value >= 10 ? number_format($value, 0) : number_format($value, 1)) . ' ' . $unit;
            $value /= 1024;
        }
        return $bytes . ' B';
    }
}
