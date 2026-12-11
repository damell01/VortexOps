<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('marketplace_orders', function(Blueprint $table) {
            $table->foreignId('house_business_id')->nullable()->constrained('businesses')->restrictOnDelete();
            $table->foreignId('included_show_id')->nullable()->constrained('shows')->restrictOnDelete();
        });
        Schema::table('marketplace_assignment_history', function(Blueprint $table) {
            $table->unsignedBigInteger('previous_house_business_id')->nullable();
            $table->unsignedBigInteger('house_business_id')->nullable();
            $table->unsignedBigInteger('previous_included_show_id')->nullable();
            $table->unsignedBigInteger('included_show_id')->nullable();
        });
    }
    public function down(): void {
        Schema::table('marketplace_assignment_history', function(Blueprint $table) {
            $table->dropColumn(['previous_house_business_id','house_business_id','previous_included_show_id','included_show_id']);
        });
        Schema::table('marketplace_orders', function(Blueprint $table) {
            $table->dropConstrainedForeignId('house_business_id');
            $table->dropConstrainedForeignId('included_show_id');
        });
    }
};
