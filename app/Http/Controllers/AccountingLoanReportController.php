<?php

namespace App\Http\Controllers;

use App\Services\AccountingLoanReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AccountingLoanReportController extends Controller
{
    private const COLUMNS = [
        'loan_id' => 'Loan ID',
        'streamer' => 'Streamer',
        'label' => 'Loan',
        'created_date' => 'Created',
        'current_status' => 'Current status',
        'original_amount' => 'Original amount',
        'current_balance' => 'Current balance',
        'period_manual_payments' => 'Manual payments',
        'period_payroll_payments' => 'Payroll deductions',
        'period_other_payments' => 'Other payments',
        'period_total_payments' => 'Total payments',
        'lifetime_recorded_payments' => 'Lifetime payments',
        'unreconciled_balance_difference' => 'Balance difference',
    ];

    public function show(Request $request, AccountingLoanReport $report)
    {
        return $this->respond($request, $report, download: false);
    }

    public function download(Request $request, AccountingLoanReport $report)
    {
        return $this->respond($request, $report, download: true);
    }

    public function adminViewData(Request $request): array
    {
        abort_unless(\App\Filament\Pages\AccountingReports::canAccess(),403);
        return $this->respond($request,app(AccountingLoanReport::class),false)->original->getData();
    }

    private function respond(Request $request, AccountingLoanReport $report, bool $download)
    {
        abort_unless($request->user()->isAccounting() || \App\Filament\Pages\AccountingReports::canAccess(), 403);

        $businesses = $request->user()->isAccounting() ? $request->user()->accountingBusinesses()->orderBy('name')->pluck('name', 'businesses.id') : \App\Models\Business::orderBy('name')->pluck('name','id');
        $today = now('America/Chicago');
        $validator = Validator::make($request->query() + [
            'business' => $businesses->keys()->first(),
            'from' => $today->copy()->startOfMonth()->toDateString(),
            'until' => $today->toDateString(),
        ], [
            'business' => ['nullable', 'integer', Rule::in($businesses->keys()->all())],
            'from' => ['required', 'date_format:Y-m-d'],
            'until' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        if ($validator->fails()) {
            if (!$request->user()->isAccounting()) abort(422,'Invalid loan report filters.');
            return redirect()->route('accounting.loans')->withErrors($validator)->withInput();
        }

        $filters = $validator->validated();
        $businessId = (int) $filters['business'];
        $business = $businesses->get($businessId);
        $rows = $business === null
            ? collect()
            : $report->between($filters['from'], $filters['until'], $businessId);
        $headers = ['Cache-Control' => 'private, no-store'];

        if ($download) {
            abort_if($business === null, 403);

            return response()->streamDownload(function () use ($rows, $business, $filters): void {
                $output = fopen('php://output', 'w');
                fputcsv($output, ['Business', 'From', 'Through', ...array_values(self::COLUMNS)], escape: '');

                foreach ($rows as $row) {
                    $values = array_map(fn (string $key) => $this->formatCell($row[$key]), array_keys(self::COLUMNS));
                    fputcsv($output, [$this->csvText($business), $filters['from'], $filters['until'], ...array_map($this->csvText(...), $values)], escape: '');
                }

                fclose($output);
            }, 'accounting-loans-'.$filters['from'].'-to-'.$filters['until'].'.csv', $headers + ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->view('accounting.loans', [
            'businesses' => $businesses,
            'businessId' => $businessId,
            'filters' => $filters,
            'columns' => self::COLUMNS,
            'rows' => $rows->map(fn (array $row) => array_map($this->formatCell(...), $row)),
        ], 200, $headers);
    }

    private function formatCell(mixed $value): mixed
    {
        return is_float($value) ? number_format($value, 2, '.', '') : $value;
    }

    private function csvText(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^(?:\s*[=+\-@]|[\t\r\n])/u', $value) && ! is_numeric($value)
            ? "'".$value
            : $value;
    }
}
