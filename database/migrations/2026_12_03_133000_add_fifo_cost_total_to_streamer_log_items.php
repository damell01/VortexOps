<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('streamer_log_items', fn (Blueprint $table) => $table->decimal('fifo_cost_total', 16, 2)->nullable()); }
    public function down(): void { Schema::table('streamer_log_items', fn (Blueprint $table) => $table->dropColumn('fifo_cost_total')); }
};
