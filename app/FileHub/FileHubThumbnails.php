<?php

namespace App\FileHub;

use App\Models\FileHubVersion;
use Illuminate\Support\Facades\Storage;

/**
 * Small pictures for the grid, so a card never pulls the whole image.
 *
 * Made with PHP's own GD extension (no package) the first time a card asks,
 * then kept next to the files under thumbs/ on the File Hub disk. A version
 * never changes once written, so its thumbnail never goes stale. Callers must
 * already have checked that the person can view the document: this only reads
 * and writes pictures.
 */
final class FileHubThumbnails
{
    /** Longest side of a thumbnail, in pixels (cards are about 240px wide, so this covers 2x screens). */
    public const SIZE = 480;

    /** Images larger than this are not decoded: GD holds every pixel in memory. */
    private const MAX_PIXELS = 24_000_000;

    private const MAX_BYTES = 30 * 1024 * 1024;

    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagecreatetruecolor')
            && (function_exists('imagewebp') || function_exists('imagepng'));
    }

    /** @return array{path: string, mime: string}|null where the thumbnail sits on the version's disk, or null when none can be made */
    public function for(FileHubVersion $version): ?array
    {
        $ext = strtolower((string) $version->extension);
        if (! in_array($ext, FileTypes::INLINE_IMAGES, true) || ! self::available()) return null;

        $format = function_exists('imagewebp') ? 'webp' : 'png';
        $target = 'thumbs/'.($version->id % 100).'/'.$version->id.'-'.self::SIZE.'.'.$format;
        $mime = 'image/'.$format;
        $disk = Storage::disk($version->disk);
        if ($disk->exists($target)) return ['path' => $target, 'mime' => $mime];

        try {
            if (! $disk->exists($version->path) || $disk->size($version->path) > self::MAX_BYTES) return null;
            $source = $disk->path($version->path);
            $info = @getimagesize($source);
            if (! $info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) return null;

            $image = @imagecreatefromstring((string) file_get_contents($source));
            if (! $image) return null;
            $image = $this->upright($image, $source, $info[2]);

            $w = imagesx($image);
            $h = imagesy($image);
            $scale = min(1, self::SIZE / max($w, $h));
            $tw = max(1, (int) round($w * $scale));
            $th = max(1, (int) round($h * $scale));
            $thumb = imagecreatetruecolor($tw, $th);
            imagealphablending($thumb, false);
            imagesavealpha($thumb, true);
            imagefill($thumb, 0, 0, imagecolorallocatealpha($thumb, 0, 0, 0, 127));
            imagecopyresampled($thumb, $image, 0, 0, 0, 0, $tw, $th, $w, $h);
            unset($image);

            ob_start();
            $format === 'webp' ? imagewebp($thumb, null, 78) : imagepng($thumb, null, 7);
            $bytes = (string) ob_get_clean();
            unset($thumb);
            if ($bytes === '') return null;

            $disk->put($target, $bytes);

            return ['path' => $target, 'mime' => $mime];
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Phone photos are stored sideways with an EXIF note; turn them the right way up. */
    private function upright(\GdImage $image, string $path, int $type): \GdImage
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) return $image;
        $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        $turned = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => null,
        };
        return $turned ?: $image;
    }
}
