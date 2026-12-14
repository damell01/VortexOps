<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('streamer_log_items', function (Blueprint $table): void {
            $table->decimal('logged_unit_cost', 12, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('streamer_log_items', function (Blueprint $table): void {
            $table->dropColumn('logged_unit_cost');
        });
    }
};
