<nav class="accounting-mockup-tabs" aria-label="Accounting reports">
    @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loans'] as $tab=>$label)
        <a @if($report===$tab) aria-current="page" @endif href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : ($tab==='loans'?'accounting.loans':'accounting.reports'),['report'=>$tab,'business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']]) }}" style="display:inline-flex;align-items:center;gap:6px"><x-filament::icon :icon="(['sales'=>'heroicon-o-chart-bar','payroll'=>'heroicon-o-banknotes','loans'=>'heroicon-o-credit-card','expenses'=>'heroicon-o-receipt-percent','profit'=>'heroicon-o-arrow-trending-up'])[$tab]" class="h-4 w-4 shrink-0" aria-hidden="true" /> {{ $label }}</a>
    @endforeach
    @if(auth()->user()?->isOwner() && !auth()->user()->isAccounting())
        <a href="{{ route('accounting.expenses.manage',['business'=>$businessId,'month'=>substr($filters['until'],0,7)]) }}" style="display:inline-flex;align-items:center;gap:6px"><x-filament::icon icon="heroicon-o-receipt-percent" class="h-4 w-4 shrink-0" aria-hidden="true" /> Expenses</a>
    @endif
</nav>
