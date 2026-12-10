<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('weekly_payout_batches', function (Blueprint $table) {
            $table->json('loan_deduction_overrides')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('weekly_payout_batches', function (Blueprint $table) {
            $table->dropColumn('loan_deduction_overrides');
        });
    }
};
