<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->index(['causer_id', 'id'], 'vx_activity_causer_id_idx');
            $table->index(['subject_type', 'id'], 'vx_activity_subject_id_idx');
            $table->index(['description', 'id'], 'vx_activity_event_id_idx');
            $table->index(['created_at', 'id'], 'vx_activity_created_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            foreach (['vx_activity_causer_id_idx', 'vx_activity_subject_id_idx',
                'vx_activity_event_id_idx', 'vx_activity_created_id_idx'] as $index) {
                $table->dropIndex($index);
            }
        });
    }
};
