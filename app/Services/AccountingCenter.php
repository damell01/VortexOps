<?php

namespace App\Services;

use App\Http\Controllers\AccountingReportController;
use App\Http\Controllers\AccountingWorkbookController;
use App\Models\Streamer;
use App\Models\User;
use App\Support\AccountingSalesWorkbook;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The accounting center's Overview and streamer record pages.
 *
 * Nothing here computes a figure of its own: every amount comes from
 * AccountingProfitReport, AccountingBusinessProfit, the payroll and sales
 * worksheets, AccountingLoanReport or the refunds worksheet. Period-wide
 * rows are combined with AccountingProfitReport::summarize() and the
 * workbook ratios with AccountingWorkbookController::project(), the same
 * code the workbook uses.
 */
final class AccountingCenter
{
    public function __construct(
        private AccountingProfitReport $profit,
        private AccountingBusinessProfit $businessProfit,
    ) {}

    /** Businesses this person may report on, by id. */
    public function businesses(User $user): Collection
    {
        return $user->isAccounting()
            ? $user->accountingBusinesses()->orderBy('name')->pluck('name', 'businesses.id')
            : \App\Models\Business::orderBy('name')->pluck('name', 'id');
    }

    /** Validated business and dates; a business outside the person's access is refused. */
    public function filters(Request $request, Collection $businesses): array
    {
        $preferred = BusinessChannelNet::vcxId();
        $today = now('America/Chicago');
        $filters = validator($request->query() + [
            'business' => $preferred && $businesses->has($preferred) ? $preferred : $businesses->keys()->first(),
            'from' => $today->copy()->startOfMonth()->toDateString(),
            'until' => $today->toDateString(),
        ], [
            'business' => ['required', 'integer', Rule::in($businesses->keys()->all())],
            'from' => ['required', 'date_format:Y-m-d'],
            'until' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();
        $filters['business'] = (int) $filters['business'];

        return $filters;
    }

    public function overview(int $businessId, string $from, string $until, Request $request): array
    {
        $rows = $this->profit->between($businessId, $from, $until);
        $detail = $rows->reject(fn ($row) => $row->streamer === 'Total')->values();
        $total = $this->workbookRow($this->profit->summarize($detail, 'Selected period'));
        $monthly = $this->businessProfit->monthly($businessId, $from, $until, $rows);
        $months = $monthly->filter(fn ($row) => strlen($row->month) === 7)
            ->map(fn ($row) => (object) ((array) $row + ['gross' => $rows->firstWhere('month', $row->month.' subtotal')?->gross]))->values();
        $profit = $this->combineYears($monthly->filter(fn ($row) => str_ends_with($row->month, 'selected-period total')));

        $streamers = $detail->groupBy('streamer_id')->map(function (Collection $group) {
            $row = $this->workbookRow($this->profit->summarize($group, 'Selected period'));
            $row['streamer_id'] = $group->first()->streamer_id;
            $row['streamer'] = $group->first()->streamer;

            return $row;
        })->sortByDesc(fn ($row) => $row['gross'] ?? -INF)->values();

        $sales = app(AccountingReportController::class)->workbookData(
            $request->duplicate(['business' => $businessId, 'from' => $from, 'until' => $until]), 'sales')['rows'];
        $channels = $sales->groupBy(fn ($row) => $row->channel ?? 'No channel')
            ->map(fn (Collection $group, $channel) => ['channel' => $channel] + AccountingSalesWorkbook::totals($group))
            ->sortByDesc(fn ($row) => $row['sales_revenue'] ?? -INF)->values();

        return compact('total', 'months', 'profit', 'streamers', 'channels');
    }

    public function streamer(int $businessId, Streamer $streamer, string $from, string $until, Request $request): array
    {
        $lines = $this->profit->lines($businessId, $from, $until)
            ->filter(fn ($line) => (int) $line->streamer_id === $streamer->id)
            ->sortBy([['show_date', 'asc'], [fn ($line) => $line->show_id ?? 0, 'asc']])->values();
        $months = $this->profit->between($businessId, $from, $until)
            ->filter(fn ($row) => $row->streamer !== 'Total' && (int) ($row->streamer_id ?? 0) === $streamer->id)->values();
        $total = $months->isEmpty() ? null : $this->workbookRow($this->profit->summarize($months, 'Selected period'));
        $months = $months->map(fn ($row) => $this->workbookRow($row));

        $scope = $request->duplicate(['business' => $businessId, 'from' => $from, 'until' => $until]);
        $payments = app(AccountingReportController::class)->workbookData($scope, 'payroll')['rows']
            ->filter(fn ($row) => (int) $row->streamer_id === $streamer->id)->values();
        $paymentTotals = [];
        foreach (['sales_pay', 'tips_pay', 'profit_share_pay', 'other_pay', 'compensation', 'loan', 'ledger', 'net'] as $key) {
            $paymentTotals[$key] = $payments->contains(fn ($row) => $row->$key === null) ? null : round($payments->sum($key), 2);
        }
        $loans = app(AccountingLoanReport::class)->between($from, $until, $businessId, $streamer->id);
        $charges = AccountingWorkbookController::refunds($businessId, ['from' => $from, 'until' => $until], $streamer->id)['rows'];

        return compact('lines', 'months', 'total', 'payments', 'paymentTotals', 'loans', 'charges');
    }

    /** A profit row with the workbook's own ratio columns (Profit Per Hour and Margin use Bus Rev). */
    private function workbookRow(object $row): array
    {
        $projected = AccountingWorkbookController::project('profit', AccountingProfitReport::COLUMNS, collect([(object) (['streamer' => 'Selected'] + (array) $row)]), collect())['rows']->first();

        return $projected + ['compensation' => $row->compensation ?? null, 'month' => $row->month];
    }

    /** Year total rows combined for a period that spans years; a figure missing in any year stays missing. */
    private function combineYears(Collection $years): ?array
    {
        if ($years->isEmpty()) return null;
        $out = [];
        foreach (['business_revenue', 'burden', 'covered_salaries', 'covered_expenses', 'other_salaries', 'other_expenses','inventory_promotion','inventory_donation','burden_balance', 'profit', 'recorded_compensation'] as $key) {
            $out[$key] = $years->contains(fn ($row) => $row->$key === null) ? null : round($years->sum($key), 2);
        }
        $out['complete'] = $years->every(fn ($row) => $row->status === 'Recorded inputs complete');

        return $out;
    }
}
