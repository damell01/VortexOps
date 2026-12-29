<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            // Null is intentionally unknown legacy provenance, not automatic.
            $table->json('automatic_calculation')->nullable();
        });
        Schema::table('weekly_payout_batches', function (Blueprint $table) {
            $table->json('payout_exclusions')->nullable();
            $table->json('auto_refresh_review')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('weekly_payout_batches', function (Blueprint $table) {
            $table->dropColumn(['payout_exclusions', 'auto_refresh_review']);
        });
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropColumn('automatic_calculation');
        });
    }
};
