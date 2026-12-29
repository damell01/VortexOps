<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Exact historical identity and cents, never inferred from text
        // markers or a subsequently edited streamer name/settings row.
        Schema::create('shared_weekly_burdens', function (Blueprint $table) {
            $table->id();
            $table->string('arrangement_key', 80);
            $table->date('period_start');
            $table->date('period_end');
            $table->date('payday');
            $table->unsignedBigInteger('show_id');
            $table->unsignedBigInteger('streamer_id');
            $table->unsignedBigInteger('recipient_id');
            $table->json('member_ids');
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('monthly_cap_cents');
            $table->unsignedTinyInteger('monthly_max_weeks');
            $table->foreignId('weekly_payout_batch_id')->constrained('weekly_payout_batches')->cascadeOnDelete();
            $table->foreignId('allowance_payout_id')->nullable()->constrained('payouts')->nullOnDelete();
            $table->timestamps();
            $table->unique(['arrangement_key', 'period_start'], 'weekly_burden_arrangement_period_unique');
            $table->unique('allowance_payout_id');
            $table->index(['arrangement_key', 'payday']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_weekly_burdens');
    }
};
