<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FileHubRecentView extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'document_id', 'viewed_at'];

    protected $casts = ['viewed_at' => 'datetime'];
}
