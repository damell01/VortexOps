<?php

namespace App\Console\Commands;

use App\Models\WeeklyPayoutBatch;
use App\Models\StreamerLogEntry;
use App\Models\StreamerLoanPayment;
use Illuminate\Console\Command;

class PayrollAudit extends Command
{
    protected $signature = 'vortex:payroll-audit {run}';
    protected $description = 'Inspect payroll totals, preserved postings and missing report inputs without writing data';

    public function handle(): int
    {
        $run = WeeklyPayoutBatch::findOrFail($this->argument('run'));
        $lines = $run->payouts()->get();
        $reports = StreamerLogEntry::whereIn('show_id', $lines->pluck('show_id')->filter()->unique())->get();
        $this->line(json_encode([
            'run' => $run->id, 'status' => $run->status,
            'stored_total' => $run->total_payout,
            'line_total' => round($lines->sum('calculated_payout'), 2),
            'loan_deductions' => round($lines->sum('loan_repayment_deducted'), 2),
            'ledger_deductions' => round($lines->sum('ledger_charges_deducted'), 2),
            'loan_payments' => StreamerLoanPayment::where('source', 'payroll')->where('note', 'like', 'Pay Run #'.$run->id.' · payout #%')->get(['id','streamer_loan_id','amount']),
            'report_inputs' => $lines->whereIn('payout_type', ['shift_share','profit_share','pwe_labels'])->whereNotNull('show_id')->map(function ($line) use ($reports) {
                $report = $reports->first(fn ($r) => $r->show_id == $line->show_id && $r->streamer_id == $line->streamer_id);
                return ['show_id' => $line->show_id, 'streamer_id' => $line->streamer_id,
                    'status' => $report?->status, 'pwe' => $report?->pwe_count,
                    'labels' => $report?->label_count, 'shipments' => $report?->number_of_shipments,
                    'product_cost' => $report?->product_cost];
            })->values(),
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}
