<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('marketplace_orders',function(Blueprint $table) {
            $table->decimal('accounting_product_cost',14,2)->nullable();
            $table->decimal('accounting_compensation',14,2)->nullable();
            $table->decimal('accounting_burden',14,2)->nullable();
            $table->foreignId('accounting_streamer_id')->nullable()->constrained('streamers')->restrictOnDelete();
            $table->foreignId('accounting_business_id')->nullable()->constrained('businesses')->restrictOnDelete();
        });
    }
    public function down(): void {
        Schema::table('marketplace_orders',function(Blueprint $table) {
            $table->dropConstrainedForeignId('accounting_streamer_id');
            $table->dropConstrainedForeignId('accounting_business_id');
            $table->dropColumn(['accounting_product_cost','accounting_compensation','accounting_burden']);
        });
    }
};