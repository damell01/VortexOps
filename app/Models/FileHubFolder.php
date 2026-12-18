<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A File Hub folder. Access is decided by App\FileHub\FileHubAccess, never here. */
class FileHubFolder extends Model
{
    protected $fillable = ['parent_id', 'name', 'description', 'color', 'inherits_permissions', 'owner_id', 'created_by', 'archived_at', 'archived_by'];

    protected $casts = [
        'inherits_permissions' => 'boolean',
        'archived_at' => 'datetime',
    ];

    public function parent(): BelongsTo { return $this->belongsTo(self::class, 'parent_id'); }
    public function children(): HasMany { return $this->hasMany(self::class, 'parent_id'); }
    public function documents(): HasMany { return $this->hasMany(FileHubDocument::class, 'folder_id'); }
    public function permissions(): HasMany { return $this->hasMany(FileHubFolderPermission::class, 'folder_id'); }
    public function owner(): BelongsTo { return $this->belongsTo(User::class, 'owner_id'); }

    public function scopeActive(Builder $q): Builder { return $q->whereNull('archived_at'); }

    public function isArchived(): bool { return $this->archived_at !== null; }
}
