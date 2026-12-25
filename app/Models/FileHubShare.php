<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FileHubShare extends Model
{
    protected $fillable = ['document_id', 'shared_with', 'shared_by', 'message'];

    public function sharer(): BelongsTo { return $this->belongsTo(User::class, 'shared_by'); }
}
