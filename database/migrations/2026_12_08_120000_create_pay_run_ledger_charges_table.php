<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ledger chargebacks (Estill shipping charges, refunds, adjustments) carried
 * into a pay run: one row per ledger line per run, so a line a run could not
 * fit, or that someone removed, keeps its history on that run.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('pay_run_ledger_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('weekly_payout_batch_id')->constrained('weekly_payout_batches')->cascadeOnDelete();
            $table->foreignId('streamer_id')->constrained('streamers')->cascadeOnDelete();
            $table->foreignId('whatnot_ledger_entry_id')->constrained('whatnot_ledger_entries')->cascadeOnDelete();
            $table->foreignId('show_id')->nullable()->constrained('shows')->nullOnDelete();
            $table->string('category', 30);
            $table->decimal('ledger_amount', 12, 2);   // Whatnot's signed amount: a charge is negative
            $table->decimal('amount', 12, 2);          // to withhold (positive) or give back (negative)
            $table->decimal('deducted_amount', 12, 2)->default(0);
            // pending (draft) · deducted · removed (waived) · carried (did not fit; next run)
            $table->string('status', 20)->default('pending');
            $table->boolean('edited')->default(false);
            $table->text('reason')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['weekly_payout_batch_id', 'whatnot_ledger_entry_id'], 'prlc_run_entry_unique');
            $table->index(['whatnot_ledger_entry_id', 'status'], 'prlc_entry_status_idx');
            $table->index(['streamer_id', 'status'], 'prlc_streamer_status_idx');
        });

        Schema::table('payouts', function (Blueprint $table) {
            $table->decimal('ledger_charges_deducted', 12, 2)->default(0);
        });

        // Each pay run type says whether its runs carry chargebacks: on for
        // wage, profit-share and all-at-once types, off for tips and one-off.
        Schema::table('pay_run_types', function (Blueprint $table) {
            $table->boolean('ledger_charges')->default(true);
        });
        \Illuminate\Support\Facades\DB::table('pay_run_types')->whereIn('kind', ['tips', 'other'])->update(['ledger_charges' => false]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('pay_run_types', 'ledger_charges')) {
            Schema::table('pay_run_types', fn (Blueprint $table) => $table->dropColumn('ledger_charges'));
        }
        if (Schema::hasColumn('payouts', 'ledger_charges_deducted')) {
            Schema::table('payouts', fn (Blueprint $table) => $table->dropColumn('ledger_charges_deducted'));
        }
        Schema::dropIfExists('pay_run_ledger_charges');
    }
};
