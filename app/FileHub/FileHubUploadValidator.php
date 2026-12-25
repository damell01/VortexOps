<?php

namespace App\FileHub;

use Illuminate\Http\UploadedFile;

/**
 * Checks an upload before anything is stored: size, an allowed extension, and
 * that the file's actual bytes match that extension. Executables, scripts and
 * HTML are refused however they are named.
 */
final class FileHubUploadValidator
{
    /** Extensions refused even if someone adds them to the allow-list. */
    private const NEVER = ['php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phps', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'exe', 'dll', 'com', 'bat', 'cmd', 'msi', 'js', 'mjs', 'html', 'htm', 'xhtml', 'shtml', 'jsp', 'asp', 'aspx', 'htaccess', 'jar', 'vbs', 'ps1', 'scr', 'svgz'];

    /** @return array{0: string, 1: string} [extension, safe original name] */
    public static function validate(UploadedFile $file): array
    {
        if (! $file->isValid()) throw new FileHubException('The upload didn\'t finish. Try again.');

        $max = max(1, (int) config('filehub.max_upload_mb', 50)) * 1024 * 1024;
        if ((int) $file->getSize() > $max) {
            throw new FileHubException('Files can be at most '.config('filehub.max_upload_mb', 50).' MB.');
        }

        $original = self::safeName($file->getClientOriginalName());
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));

        // "invoice.php.pdf" is fine as a PDF, but no part of the name may be a script type.
        $parts = array_map('strtolower', explode('.', $original));
        array_shift($parts);
        foreach ($parts as $part) {
            if (in_array($part, self::NEVER, true)) throw new FileHubException('That type of file can\'t be uploaded.');
        }

        if ($extension === '' || ! FileTypes::allowedExtension($extension)) {
            throw new FileHubException('.'.($extension ?: '?').' files can\'t be uploaded here.');
        }

        $sniffed = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: null;
        if (! FileTypes::mimeMatches($extension, $sniffed)) {
            throw new FileHubException('This file\'s contents don\'t match its .'.$extension.' name.');
        }

        if ($extension === 'svg' && self::svgHasScript($file->getRealPath())) {
            throw new FileHubException('This SVG contains scripts and can\'t be uploaded.');
        }

        return [$extension, $original];
    }

    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $name = ltrim($name, '.');
        if ($name === '') $name = 'file';
        if (mb_strlen($name) > 150) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $name = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 140).($ext ? '.'.$ext : '');
        }

        return $name;
    }

    private static function svgHasScript(string $path): bool
    {
        $head = (string) file_get_contents($path, false, null, 0, 2 * 1024 * 1024);

        return (bool) preg_match('/<script|on[a-z]+\s*=|javascript:|<foreignObject/i', $head);
    }
}
