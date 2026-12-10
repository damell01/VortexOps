<?php

namespace App\Services;

use App\Models\StreamerLoan;
use Illuminate\Support\Collection;

/** Current loan balances and recorded payment activity; not a historical balance reconstruction. */
final class AccountingLoanReport
{
    public function between(string $from, string $until, ?int $businessId = null, ?int $streamerId = null): Collection
    {
        return StreamerLoan::query()
            ->with(['streamer', 'payments' => fn ($q) => $q->whereDate('payment_date', '>=', $from)->whereDate('payment_date', '<=', $until)])
            ->when($businessId !== null, fn ($q) => $q->whereHas('streamer', fn ($s) => $s->where('business_id', $businessId)))
            ->when($streamerId !== null, fn ($q) => $q->where('streamer_id', $streamerId))
            ->orderBy('id')->get()->map(function (StreamerLoan $loan) {
                $payments = $loan->payments;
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
                    'period_manual_payments' => round((float) $payments->where('source', 'manual')->sum('amount'), 2),
                    'period_other_payments' => round((float) $payments->where('source', '!=', 'manual')->sum('amount'), 2),
                    'period_total_payments' => round((float) $payments->sum('amount'), 2),
                ];
            });
    }
}
