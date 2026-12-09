<?php
namespace App\Filament\Pages;

use App\Models\Payout;
use App\Services\BusinessChannelNet;
use Filament\Pages\Page;
use Livewire\Attributes\Computed;

class CollectsChannelPayouts extends Page
{
    use \App\Filament\Concerns\HasAdminNavVisibility;
    protected static ?string $title = 'Channel Payouts';
    protected static ?string $slug = 'channel-payouts';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';
    protected static string|\UnitEnum|null $navigationGroup = 'Payroll';
    protected static ?int $navigationSort = 12;
    #[\Livewire\Attributes\Url]
    public string $businessTab = 'collects';
    #[\Livewire\Attributes\Url]
    public string $from = '';
    #[\Livewire\Attributes\Url]
    public string $until = '';

    public static function canAccess(): bool
    {
        return PayrollOverview::canAccess() && (bool) auth()->user()?->canSeeBusinessFinancials()
            && ! \App\Support\NavVisibility::isHiddenForUser(static::class, auth()->user());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        [$from,$until] = \App\Support\PaySchedule::periodFor(now());
        $this->from = $this->from ?: $from->toDateString();
        $this->until = $this->until ?: $until->toDateString();
    }

    public function getView(): string { return 'filament.pages.collects-channel-payouts'; }

    #[Computed]
    public function rows(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(),403);
        $this->validate(['from'=>'required|date_format:Y-m-d','until'=>'required|date_format:Y-m-d|after_or_equal:from']);
        $business = $this->businessTab === 'estill' ? \App\Services\LedgerChargeReport::chargedBusinessId() : BusinessChannelNet::vcxId();
        return app(\App\Services\ChannelPayoutReport::class)->rows($business, $this->from, $this->until, $this->businessTab !== 'estill');
    }

    public function export(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $rows = $this->rows;
        return response()->streamDownload(function () use ($rows) {
            $out=fopen('php://output','w');
            fputcsv($out,['Streamer','Channel','Status','Shows','Tips included','Payroll ledger deductions','Recorded payout']);
            foreach ($rows as $row) fputcsv($out,array_values($row));
            fclose($out);
        },'channel-payouts-'.$this->businessTab.'.csv',['Content-Type'=>'text/csv']);
    }
}
