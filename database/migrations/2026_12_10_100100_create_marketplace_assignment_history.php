<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('marketplace_assignment_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_order_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('previous_streamer_id')->nullable();
            $table->unsignedBigInteger('streamer_id')->nullable();
            $table->unsignedBigInteger('actor_id');
            $table->text('reason');
            $table->timestamp('created_at');
        });
    }
    public function down(): void { Schema::dropIfExists('marketplace_assignment_history'); }
};
