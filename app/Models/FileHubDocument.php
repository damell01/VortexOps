<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A File Hub document: the record people see. Its bytes live in FileHubVersion rows. */
class FileHubDocument extends Model
{
    protected $fillable = ['folder_id', 'name', 'description', 'tags', 'extension', 'mime_type', 'size', 'current_version_id', 'inherits_permissions', 'owner_id', 'created_by', 'updated_by', 'archived_at', 'archived_by'];

    protected $casts = [
        'tags' => 'array',
        'inherits_permissions' => 'boolean',
        'archived_at' => 'datetime',
        'size' => 'integer',
    ];

    public function folder(): BelongsTo { return $this->belongsTo(FileHubFolder::class, 'folder_id'); }
    public function versions(): HasMany { return $this->hasMany(FileHubVersion::class, 'document_id')->orderByDesc('version_number'); }
    public function currentVersion(): BelongsTo { return $this->belongsTo(FileHubVersion::class, 'current_version_id'); }
    public function permissions(): HasMany { return $this->hasMany(FileHubDocumentPermission::class, 'document_id'); }
    public function owner(): BelongsTo { return $this->belongsTo(User::class, 'owner_id'); }
    public function updater(): BelongsTo { return $this->belongsTo(User::class, 'updated_by'); }

    public function scopeActive(Builder $q): Builder { return $q->whereNull('archived_at'); }

    public function isArchived(): bool { return $this->archived_at !== null; }

    /** pdf, spreadsheet, word, image, text, csv, presentation, archive, media, other */
    public function kind(): string
    {
        return \App\FileHub\FileTypes::kind($this->extension);
    }
}
