<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('payouts',function(Blueprint $table) {
            $table->foreignId('marketplace_order_id')->nullable()->constrained('marketplace_orders')->restrictOnDelete();
            $table->string('marketplace_component',20)->nullable();
            $table->unique(['marketplace_order_id','marketplace_component'],'marketplace_payout_component_unique');
        });
    }
    public function down(): void {
        Schema::table('payouts',function(Blueprint $table) {
            $table->dropUnique('marketplace_payout_component_unique');
            $table->dropConstrainedForeignId('marketplace_order_id');
            $table->dropColumn('marketplace_component');
        });
    }
};