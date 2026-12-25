<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HasAdminNavVisibility;
use App\Filament\Resources\WhatnotLedgerResource;
use App\Models\Streamer;
use App\Services\LedgerChargeReport;
use App\Support\NavVisibility;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UnchargedLedgers extends Page
{
    use HasAdminNavVisibility;

    protected static string|\UnitEnum|null $navigationGroup = 'Payroll';
    protected static ?int $navigationSort = 13;
    protected static ?string $title = 'Uncharged ledgers';
    protected static ?string $slug = 'uncharged-ledgers';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-receipt-refund';

    public string $from = '';
    public string $until = '';
    public string $status = '';
    public string $streamer = '';

    public string $channel = '';
    public string $search = '';
    public string $sort = 'created_date';
    public bool $ascending = false;

    public const COLUMNS = [
        'created_date'=>'Date (UTC)', 'streamer'=>'Streamer', 'channel'=>'Channel', 'show_title'=>'Show',
        'report_status'=>'Status', 'amount'=>'Ledger amount', 'deducted_amount'=>'Payroll deduction',
        'remaining_amount'=>'Undeducted',
    ];

    public function getHeading(): string { return ''; }

    public function sortBy(string $field): void
    {
        abort_unless(array_key_exists($field, self::COLUMNS), 422);
        $this->ascending = $this->sort !== $field || !$this->ascending;
        $this->sort = $field;
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) $user?->isAdmin() && WhatnotLedgerResource::canAccess()
            && ! NavVisibility::isHiddenForUser(static::class, $user);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $today = now();
        $this->from = $today->copy()->startOfMonth()->toDateString();
        $this->until = $today->toDateString();
    }

    public function getView(): string
    {
        return 'filament.pages.uncharged-ledgers';
    }

    protected function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:200'],
            'channel' => ['nullable', 'string', 'max:255'],
            'sort' => [Rule::in(array_keys(self::COLUMNS))],
            'from' => ['required', 'date_format:Y-m-d'],
            'until' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'streamer' => ['nullable', 'integer', 'min:1', 'exists:streamers,id'],
            'status' => ['nullable', Rule::in(LedgerChargeReport::UNCHARGED_STATUSES)],
        ];
    }

    public function updated(string $property): void
    {
        $this->validate();
    }

    #[Computed]
    public function streamers(): Collection
    {
        abort_unless(static::canAccess(), 403);

        return Streamer::query()->orderBy('name')->pluck('name', 'id');
    }

    #[Computed]
    public function entries(): Collection
    {
        abort_unless(static::canAccess(), 403);
        if (Validator::make($this->only(array_keys($this->rules())), $this->rules())->fails()) {
            return collect();
        }

        return app(LedgerChargeReport::class)
            ->uncharged($this->from, $this->until, $this->streamer !== '' ? (int) $this->streamer : null);
    }

    #[Computed]
    public function matches(): Collection
    {
        $term = mb_strtolower(trim($this->search));
        return $this->entries->filter(fn ($row) =>
            ($this->channel === '' || $row->channel === $this->channel)
            && ($term === '' || str_contains(mb_strtolower(implode(' ', [
                $row->id, $row->streamer, $row->channel, $row->show_title, $row->report_status, $row->amount,
            ])), $term))
        );
    }

    #[Computed]
    public function rows(): Collection
    {
        return $this->matches
            ->filter(fn ($row) => $this->status === '' || $row->report_status === $this->status)
            ->sortBy($this->sort, SORT_REGULAR, !$this->ascending);
    }

    public function export(): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);
        $this->validate();
        $rows = $this->rows;

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Ledger ID', 'Date (UTC)', 'Streamer', 'Channel', 'Show', 'Status',
                'Signed ledger amount', 'Finalized payroll deduction', 'Signed undeducted amount'], escape: '');
            foreach ($rows as $row) {
                fputcsv($out, [
                    (int) $row->id, $row->created_date, self::csvText($row->streamer),
                    self::csvText($row->channel), self::csvText($row->show_title), $row->report_status,
                    number_format((float) $row->amount, 2, '.', ''),
                    number_format($row->deducted_amount, 2, '.', ''),
                    number_format($row->remaining_amount, 2, '.', ''),
                ], escape: '');
            }
            fclose($out);
        }, 'uncharged-ledgers.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private static function csvText(?string $value): string
    {
        $text = $value ?? '';

        return preg_match('/^[\p{Z}\p{C}]*[=+@\x2D＝＋＠－]|^[\t\r\n]/u', $text) ? "'".$text : $text;
    }
}
