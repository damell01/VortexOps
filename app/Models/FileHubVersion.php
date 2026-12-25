<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One stored file. Never edited or deleted once written: replacing a document adds a version. */
class FileHubVersion extends Model
{
    protected $fillable = ['document_id', 'version_number', 'disk', 'path', 'original_name', 'extension', 'mime_type', 'size', 'checksum', 'note', 'uploaded_by'];

    protected $casts = ['size' => 'integer', 'version_number' => 'integer'];

    protected $hidden = ['path', 'disk'];

    public function document(): BelongsTo { return $this->belongsTo(FileHubDocument::class, 'document_id'); }
    public function uploader(): BelongsTo { return $this->belongsTo(User::class, 'uploaded_by'); }
}
