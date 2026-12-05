<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const INDEXES = [
        'vx_activity_causer_id_idx' => ['causer_id', 'id'],
        'vx_activity_subject_id_idx' => ['subject_type', 'id'],
        'vx_activity_created_id_idx' => ['created_at', 'id'],
    ];

    public function up(): void
    {
        // Description is TEXT, not VARCHAR. A normal MySQL index on it
        // would fail without a prefix length. Leave event filtering intact.
        foreach (self::INDEXES as $name => $columns) {
            if (! Schema::hasIndex('activity_log', $name)) {
                Schema::table('activity_log', fn (Blueprint $table) => $table->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => $columns) {
            if (Schema::hasIndex('activity_log', $name)) {
                Schema::table('activity_log', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }
};
