<?php
namespace App\Filament\Pages;

use App\Services\CrossChannelPayoutReport;
use App\Support\BusinessTime;
use Filament\Pages\Page;
use Livewire\Attributes\Computed;

class CrossChannelPayouts extends Page
{
    protected static ?string $title = 'Cross-channel payouts';
    protected static ?string $slug = 'cross-channel-payouts';
    protected static string|\UnitEnum|null $navigationGroup = 'Payroll';
    public string $from = '';
    public string $until = '';
    public string $business = '';
    public string $channel = '';
    public string $status = 'finalized';
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isOwner();
    }
    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->from = BusinessTime::local()->startOfMonth()->toDateString();
        $this->until = BusinessTime::local()->toDateString();
    }
    public function getView(): string { return 'filament.pages.cross-channel-payouts'; }
    #[Computed]
    public function rows(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(), 403);
        $this->validate(['from'=>'required|date_format:Y-m-d','until'=>'required|date_format:Y-m-d|after_or_equal:from','business'=>'nullable|integer','channel'=>'nullable|string','status'=>'required|in:all,draft,finalized,submitted_to_adp,paid']);
        return collect(app(CrossChannelPayoutReport::class)->between($this->from, $this->until, $this->business === '' ? null : (int) $this->business))
            ->filter(fn ($r) => ($this->status === 'all' || $r['run_status'] === $this->status)
                && ($this->channel === '' || ($this->channel === 'unallocated' ? $r['channel_id'] === null : (string) $r['channel_id'] === $this->channel)));
    }
    public function export(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless(static::canAccess(), 403);
        $rows = $this->rows;
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Run','Business ID','Run status','Streamer ID','Streamer','Channel ID','Channel','Type','Recorded payout','Included tips','Loan deductions','Ledger deductions','Lines']);
            foreach ($rows as $row) fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+@\\-\\t\\r\\n]/', $v) ? "'".$v : $v, $row));
            fclose($out);
        }, 'cross-channel-payouts.csv', ['Content-Type'=>'text/csv']);
    }
}
