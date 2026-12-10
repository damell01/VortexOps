<?php
namespace App\Filament\Pages;

use App\Services\LedgerChargeReport;
use Filament\Pages\Page;
use Livewire\Attributes\Computed;

class UnchargedLedgers extends Page
{
    use \App\Filament\Concerns\HasAdminNavVisibility;
    protected static string|\UnitEnum|null $navigationGroup = 'Payroll';
    protected static ?int $navigationSort = 13;
    protected static ?string $title = 'Uncharged ledgers';
    protected static ?string $slug = 'uncharged-ledgers';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-receipt-refund';
    public string $from = '';
    public string $until = '';
    public string $status = '';
    public string $streamer = '';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin() && \App\Filament\Resources\WhatnotLedgerResource::canAccess()
            && ! \App\Support\NavVisibility::isHiddenForUser(static::class, auth()->user());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->from = now(\App\Support\BusinessTime::zone())->startOfMonth()->toDateString();
        $this->until = now()->toDateString();
    }

    public function getView(): string { return 'filament.pages.uncharged-ledgers'; }

    #[Computed]
    public function rows(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(), 403);
        $this->validate(['from'=>'required|date_format:Y-m-d','until'=>'required|date_format:Y-m-d|after_or_equal:from']);
        return app(LedgerChargeReport::class)->uncharged($this->from, $this->until, $this->streamer !== '' ? (int) $this->streamer : null)
            ->filter(fn ($row) => $this->status === '' || $row->report_status === $this->status);
    }

    public function export(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $rows = $this->rows;
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Ledger ID','Date','Streamer','Channel','Status','Signed ledger amount']);
            foreach ($rows as $row) fputcsv($out, [$row->id,$row->created_date,$row->streamer,$row->channel,$row->report_status,$row->amount]);
            fclose($out);
        }, 'uncharged-ledgers.csv', ['Content-Type'=>'text/csv']);
    }
}
