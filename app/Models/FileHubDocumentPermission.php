<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Permission\Models\Role;

class FileHubDocumentPermission extends Model
{
    protected $fillable = ['document_id', 'role_id', 'can_view', 'can_download', 'can_upload', 'can_manage'];

    protected $casts = ['can_view' => 'boolean', 'can_download' => 'boolean', 'can_upload' => 'boolean', 'can_manage' => 'boolean'];

    public function role(): BelongsTo { return $this->belongsTo(Role::class); }
}
