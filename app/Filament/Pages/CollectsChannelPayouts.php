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
    public string $businessTab = 'collects';
    public string $from = '';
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
        $this->from = $from->toDateString();
        $this->until = $until->toDateString();
    }

    public function getView(): string { return 'filament.pages.collects-channel-payouts'; }

    #[Computed]
    public function rows(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(),403);
        $this->validate(['from'=>'required|date_format:Y-m-d','until'=>'required|date_format:Y-m-d|after_or_equal:from']);
        $business = $this->businessTab === 'estill' ? \App\Services\LedgerChargeReport::chargedBusinessId() : BusinessChannelNet::vcxId();
        if (! $business) return collect();
        return Payout::query()->whereHas('streamer', fn ($q) => $q->where('business_id',$business)->where('member_type','streamer'))
            ->whereHas('show', fn ($q) => $q->inPayrollPeriod($this->from,$this->until)->where('status','!=','cancelled'))
            ->with(['show.channel','streamer'])->get()
            ->filter(fn ($p) => $this->businessTab === 'estill' || in_array(preg_replace('/[^a-z]/','',strtolower($p->show?->channel?->name ?? '')),['vortexbreaks','vortexcards'],true))
            ->groupBy(fn ($p) => $p->streamer_id.':'.$p->show->whatnot_channel_id.':'.$p->status)
            ->map(fn ($rows) => ['streamer'=>$rows->first()->streamer->name,'channel'=>$rows->first()->show->channel->name,'status'=>$rows->first()->status,
                'shows'=>$rows->pluck('show_id')->unique()->count(),'tips'=>$rows->sum('tips_included'),'deductions'=>$rows->sum('ledger_charges_deducted'),'payout'=>$rows->sum('calculated_payout')])->values();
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
