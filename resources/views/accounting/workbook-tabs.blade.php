<nav class="accounting-mockup-tabs" aria-label="Accounting reports">
    @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loans'] as $tab=>$label)
        <a @if($report===$tab) aria-current="page" @endif href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : ($tab==='loans'?'accounting.loans':'accounting.reports'),['report'=>$tab,'business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']]) }}">{{ $label }}</a>
    @endforeach
    @if(auth()->user()?->isOwner() && !auth()->user()->isAccounting())
        <a href="{{ route('accounting.expenses.manage',['business'=>$businessId,'month'=>substr($filters['until'],0,7)]) }}">Expenses</a>
    @endif
</nav>
