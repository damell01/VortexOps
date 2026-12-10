<?php

namespace App\Filament\Pages;

use App\Models\WeeklyPayoutBatch;
use App\Models\Business;
use App\Services\BusinessChannelNet;
use App\Services\CrossChannelPayoutReport;
use App\Support\AdminModules;
use App\Support\BusinessTime;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CrossChannelPayouts extends Page
{
    protected static ?string $title = 'Total Payouts';

    protected static ?string $slug = 'cross-channel-payouts';

    protected static string|\UnitEnum|null $navigationGroup = 'Payroll';

    protected string $view = 'filament.pages.cross-channel-payouts';

    public string $from = '';

    public string $until = '';

    public string $channelScope = 'all';

    public ?int $businessId = null;

    public string $status = 'closed';

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        return AdminModules::isEnabled('payouts') && (bool) auth()->user()?->isOwner();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $today = BusinessTime::local();
        $this->businessId = BusinessChannelNet::vcxId() ?? $this->businesses()->keys()->first();
        $this->from = $today->copy()->subDays(30)->toDateString();
        $this->until = $today->toDateString();
    }

    public function businesses(): Collection
    {
        return Business::query()->orderBy('name')->get()->mapWithKeys(fn ($business) => [$business->id => $business->short_name ?: $business->name]);
    }

    public function selectBusiness(int $id): void
    {
        abort_unless(static::canAccess(),403);
        abort_unless($this->businesses()->has($id),404);
        $this->businessId = $id;
        unset($this->rows,$this->earnings,$this->withholding);
    }

    public function statuses(): array
    {
        return ['closed' => 'Finalized, submitted and paid'] + WeeklyPayoutBatch::statusLabels();
    }

    private function filters(): array
    {
        return [
            'businessId' => $this->businessId,
            'from' => $this->from,
            'until' => $this->until,
            'channelScope' => $this->channelScope,
            'status' => $this->status,
        ];
    }

    private function rules(): array
    {
        return [
            'businessId' => ['required','integer', Rule::in($this->businesses()->keys()->all())],
            'from' => ['required', 'date_format:Y-m-d'],
            'until' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'channelScope' => ['required', Rule::in(['pair', 'all'])],
            'status' => ['required', Rule::in(array_keys($this->statuses()))],
        ];
    }

    #[Computed]
    public function rows(): Collection
    {
        abort_unless(static::canAccess(), 403);

        $validator = Validator::make($this->filters(), $this->rules());
        if ($validator->fails()) {
            $this->setErrorBag($validator->errors());

            return collect();
        }

        $this->resetValidation();

        return collect(app(CrossChannelPayoutReport::class)->between(
            $this->from, $this->until, $this->businessId, includeLegacyBusiness: true, status: $this->status,
        ));
    }

    #[Computed]
    public function earnings(): Collection
    {
        return $this->rows
            ->filter(fn ($row) => $this->channelScope === 'all' || BusinessChannelNet::isPairChannel($row['channel']))
            ->map(fn ($row) => array_replace($row, [
                'payout_before_withholding' => round($row['recorded_payout'] + $row['recorded_loan_deductions'] + $row['recorded_ledger_deductions'], 2),
            ]));
    }

    #[Computed]
    public function withholding(): Collection
    {
        return $this->rows->groupBy(fn ($row) => $row['run_id'].':'.$row['streamer_id'])
            ->map(fn (Collection $lines) => array_replace($lines->first(), [
                'recorded_loan_deductions' => round($lines->sum('recorded_loan_deductions'), 2),
                'recorded_ledger_deductions' => round($lines->sum('recorded_ledger_deductions'), 2),
            ]))
            ->filter(fn ($row) => $row['recorded_loan_deductions'] != 0 || $row['recorded_ledger_deductions'] != 0);
    }

    public function export(): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);
        $this->validate($this->rules());
        $rows = $this->earnings->map(fn ($row) => array_replace($row, [
            'recorded_loan_deductions' => null, 'recorded_ledger_deductions' => null,
        ]))->concat($this->withholding->map(fn ($row) => array_replace($row, [
            'channel_id' => null, 'channel' => 'Unallocated', 'payout_type' => 'Run withholding',
            'payout_before_withholding' => null, 'included_tips' => null, 'lines' => null,
        ])));

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            $columns = [
                'run_id' => 'Pay run', 'business_id' => 'Run business ID',
                'week_start' => 'From', 'week_end' => 'Through', 'run_status' => 'Run status',
                'streamer_id' => 'Streamer ID', 'streamer' => 'Streamer',
                'channel_id' => 'Channel ID', 'channel' => 'Originating channel', 'payout_type' => 'Type',
                'payout_before_withholding' => 'Payout before loan and ledger withholding', 'included_tips' => 'Included tips',
                'recorded_loan_deductions' => 'Loan deductions', 'recorded_ledger_deductions' => 'Ledger deductions', 'lines' => 'Lines',
            ];
            fputcsv($out, array_values($columns), escape: '');
            foreach ($rows as $row) {
                $cells = [];
                foreach (array_keys($columns) as $key) {
                    $value = $row[$key];
                    $cells[] = is_string($value) && preg_match('/^(?:\s*[=+@-]|[\t\r\n])/', $value) ? "'".$value : $value;
                }
                fputcsv($out, $cells, escape: '');
            }
            fclose($out);
        }, 'total-payouts-'.$this->businessId.'.csv', ['Content-Type' => 'text/csv']);
    }
}
