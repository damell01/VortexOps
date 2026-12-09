<?php
namespace App\Filament\Pages;

use Filament\Pages\Page;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;

class AccountingReports extends Page
{
    protected static ?string $title = 'Accounting Reports';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-chart-bar';
    protected static string|\UnitEnum|null $navigationGroup = 'Accounting';
    public string $from = '';
    public string $until = '';
    public string $tab = 'payroll';

    public static function canAccess(): bool
    {
        $user = auth()->user();
        return $user && ($user->hasRole('accounting') || ($user->isAdmin() && $user->canSeeBusinessFinancials()));
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(),403);
        $this->from = now()->startOfMonth()->toDateString();
        $this->until = now()->toDateString();
    }

    public function getView(): string { return 'filament.pages.accounting-reports'; }

    #[Computed]
    public function rows(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(),403);
        $this->validate(['from'=>'required|date_format:Y-m-d','until'=>'required|date_format:Y-m-d|after_or_equal:from','tab'=>'required|in:payroll,loans,repayments,sales']);
        if ($this->tab === 'sales') {
            return DB::table('whatnot_daily_overviews as o')->join('whatnot_channels as c','c.id','=','o.whatnot_channel_id')
                ->whereDate('o.date','>=',$this->from)->whereDate('o.date','<=',$this->until)
                ->groupBy('c.id','c.name','o.currency')
                ->selectRaw('c.name as Channel, o.currency as Currency, SUM(o.estimated_sales) as Sales, SUM(o.estimated_earnings) as Earnings, SUM(o.marketplace_estimated_sales) as MarketplaceSales, SUM(o.marketplace_estimated_earnings) as MarketplaceEarnings, SUM(o.orders_count) as Orders')
                ->orderBy('c.name')->get();
        }
        if ($this->tab === 'loans') {
            return DB::table('streamer_loans as l')->join('streamers as s','s.id','=','l.streamer_id')
                ->leftJoin('businesses as b','b.id','=','s.business_id')
                ->orderBy('s.name')->get(['s.name as Person','b.name as Business','l.label as Loan','l.original_amount as Original','l.remaining_balance as Outstanding','l.status as Status']);
        }
        if ($this->tab === 'repayments') {
            return DB::table('streamer_loan_payments as p')->join('streamer_loans as l','l.id','=','p.streamer_loan_id')->join('streamers as s','s.id','=','l.streamer_id')
                ->whereDate('p.payment_date','>=',$this->from)->whereDate('p.payment_date','<=',$this->until)
                ->orderByDesc('p.payment_date')->get(['s.name as Person','l.label as Loan','p.payment_date as Date','p.amount as Amount','p.source as Source']);
        }
        return DB::table('payouts as p')->join('weekly_payout_batches as r','r.id','=','p.weekly_payout_batch_id')
            ->join('streamers as s','s.id','=','p.streamer_id')->leftJoin('businesses as b','b.id','=','r.business_id')
            ->whereDate('r.week_end','>=',$this->from)->whereDate('r.week_end','<=',$this->until)
            ->where('r.status','!=','draft')
            ->groupBy('s.id','s.name','b.name','p.payout_type','r.status')
            ->selectRaw('s.name as Person, b.name as Business, p.payout_type as Category, r.status as Status, SUM(p.tips_included) as Tips, SUM(p.loan_repayment_deducted) as Loans, SUM(p.ledger_charges_deducted) as Ledgers, SUM(p.calculated_payout) as Payout')
            ->orderBy('s.name')->get();
    }

    public function export(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $rows = $this->rows;
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output','w');
            if ($rows->isNotEmpty()) fputcsv($out,array_keys((array)$rows->first()));
            foreach ($rows as $row) fputcsv($out,array_map(fn ($v) => is_string($v) && preg_match('/^[=+@\\-]/',$v) && !is_numeric($v) ? "'".$v : $v,(array)$row));
            fclose($out);
        },'accounting-'.$this->tab.'.csv',['Content-Type'=>'text/csv']);
    }
}
