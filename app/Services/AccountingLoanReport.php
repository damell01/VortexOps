<?php

namespace App\Services;

use App\Models\StreamerLoan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Current loan snapshots with recorded payment activity for an inclusive date range. */
final class AccountingLoanReport
{
    /** How the calculated loan columns are produced; additive rules list their terms. */
    public const FORMULAS = [
        'period_total_payments'=>['label'=>'Period total payments','rule'=>'Sum of payments recorded against the loan with a payment date in the selected period.'],
        'period_other_payments'=>['label'=>'Period other payments','rule'=>'Period total payments − manual payments − payroll payments.','terms'=>[[1,'period_total_payments'],[-1,'period_manual_payments'],[-1,'period_payroll_payments']]],
        'current_balance'=>['label'=>'Current balance','rule'=>'The loan\'s remaining balance as recorded today, not as of the period end.'],
        'unreconciled_balance_difference'=>['label'=>'Unreconciled balance difference','rule'=>'Original amount − current balance − all recorded payments. Zero when the balance agrees with the payment history.','terms'=>[[1,'original_amount'],[-1,'current_balance'],[-1,'lifetime_recorded_payments']]],
    ];

    /**
     * Dates are payment dates (YYYY-MM-DD). The business filter uses the
     * streamer's current business assignment. Balances and status are current.
     */
    public function between(string $from, string $until, ?int $businessId = null, ?int $streamerId = null): Collection
    {
        $inPeriod = fn (Builder $query) => $query
            ->whereDate('payment_date', '>=', $from)
            ->whereDate('payment_date', '<=', $until);

        return StreamerLoan::query()
            ->with('streamer:id,name,business_id')
            ->withSum('payments as lifetime_recorded_payments', 'amount')
            ->withSum(['payments as period_total_payments' => $inPeriod], 'amount')
            ->withSum(['payments as period_manual_payments' => fn (Builder $query) => $inPeriod($query)->where('source', 'manual')], 'amount')
            ->withSum(['payments as period_payroll_payments' => fn (Builder $query) => $inPeriod($query)->where('source', 'payroll')], 'amount')
            ->when($businessId !== null, fn ($q) => $q->whereHas('streamer', fn ($s) => $s->where('business_id', $businessId)))
            ->when($streamerId !== null, fn ($q) => $q->where('streamer_id', $streamerId))
            ->orderBy('id')
            ->get()
            ->map(function (StreamerLoan $loan) {
                $manual = (float) $loan->period_manual_payments;
                $payroll = (float) $loan->period_payroll_payments;
                $total = (float) $loan->period_total_payments;
                $lifetime = (float) $loan->lifetime_recorded_payments;

                return [
                    'loan_id' => $loan->id,
                    'streamer_id' => $loan->streamer_id,
                    'streamer' => $loan->streamer?->name,
                    'current_business_id' => $loan->streamer?->business_id,
                    'label' => $loan->label,
                    'created_date' => $loan->created_at?->toDateString(),
                    'original_amount' => (float) $loan->original_amount,
                    'current_balance' => (float) $loan->remaining_balance,
                    'current_status' => $loan->status,
                    'period_manual_payments' => round($manual, 2),
                    'period_payroll_payments' => round($payroll, 2),
                    'period_other_payments' => round($total - $manual - $payroll, 2),
                    'period_total_payments' => round($total, 2),
                    'lifetime_recorded_payments' => round($lifetime, 2),
                    'unreconciled_balance_difference' => round(
                        (float) $loan->original_amount - (float) $loan->remaining_balance - $lifetime,
                        2,
                    ),
                ];
            });
    }
}
