<?php

namespace App\FileHub;

/**
 * What one person may do with one folder or document.
 *
 * Manage implies everything; download and upload each imply view. Upload on a
 * document means uploading a new version of it.
 */
final class Abilities
{
    public const ALL = ['view', 'download', 'upload', 'manage'];

    public function __construct(
        public readonly bool $view = false,
        public readonly bool $download = false,
        public readonly bool $upload = false,
        public readonly bool $manage = false,
    ) {}

    public static function full(): self { return new self(true, true, true, true); }

    public static function none(): self { return new self(); }

    /** Combine role rows (OR) and apply the implications. */
    public static function fromFlags(bool $view, bool $download, bool $upload, bool $manage): self
    {
        if ($manage) return self::full();
        return new self($view || $download || $upload, $download, $upload, false);
    }

    public function can(string $ability): bool
    {
        return match ($ability) {
            'view' => $this->view,
            'download' => $this->download,
            'upload' => $this->upload,
            'manage' => $this->manage,
            default => false,
        };
    }

    /** @return array{view: bool, download: bool, upload: bool, manage: bool} */
    public function toArray(): array
    {
        return ['view' => $this->view, 'download' => $this->download, 'upload' => $this->upload, 'manage' => $this->manage];
    }
}
