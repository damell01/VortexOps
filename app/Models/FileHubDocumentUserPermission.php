<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person's access to a File Hub document, alongside the role rows. */
class FileHubDocumentUserPermission extends Model
{
    protected $fillable = ['document_id', 'user_id', 'can_view', 'can_download', 'can_upload', 'can_manage'];

    protected $casts = ['can_view' => 'boolean', 'can_download' => 'boolean', 'can_upload' => 'boolean', 'can_manage' => 'boolean'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
