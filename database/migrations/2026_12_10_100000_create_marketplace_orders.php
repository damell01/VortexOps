<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('marketplace_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatnot_channel_id')->constrained()->restrictOnDelete();
            $table->string('whatnot_order_id',191);
            $table->unsignedBigInteger('snapshot_id');
            $table->string('status')->nullable();
            $table->dateTime('ordered_at')->nullable();
            $table->decimal('subtotal',14,2)->nullable();
            $table->string('item_name')->nullable();
            $table->foreignId('streamer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->text('assignment_note')->nullable();
            $table->timestamps();
            $table->unique(['whatnot_channel_id','whatnot_order_id']);
        });
    }
    public function down(): void { Schema::dropIfExists('marketplace_orders'); }
};
