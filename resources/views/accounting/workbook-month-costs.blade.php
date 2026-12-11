@php
    $paid = $monthPay->groupBy('streamer_id');
    $shareTypes = ['profit_share','hybrid','shift_share','sales_split','custom_formula','show_tips'];
    $paidAmount = fn($lines)=>$lines->contains(fn($p)=>$p->calculated_payout===null) ? null : $lines->sum(fn($p)=>(float)$p->calculated_payout+(float)$p->loan_repayment_deducted+(float)$p->ledger_charges_deducted);
    $moneyCell = fn($v)=>$v===null?'—':\App\Support\AccountingDisplay::money($v);
    $categories = ['covered_salaries'=>'Salaries Included','other_salaries'=>'Other Salaries','covered_expenses'=>'Burden Rate Covered','other_expenses'=>'Other Expenses'];
    $items = collect(json_decode($expenseRecord?->items ?? '[]',true) ?: []);
    if($expenseRecord && $expenseRecord->items===null) {
        foreach($categories as $key=>$label) {
            if((float)$expenseRecord->$key!==0.0) $items->push(['category'=>$key,'description'=>$label.' (recorded total)','amount'=>$expenseRecord->$key]);
        }
    }
    foreach($monthSchedules as $schedule) {
        $items->push(['category'=>$schedule->category,'description'=>$schedule->description,'amount'=>$schedule->amount]);
    }
@endphp
<div class="workbook-month-financials">
    <div class="table workbook-table" role="region" aria-label="{{ $month }} paid" tabindex="0">
        <table><thead><tr><th colspan="3">{{ \Illuminate\Support\Carbon::parse($month.'-01')->format('F') }} Paid</th></tr><tr><th scope="col">Team</th><th scope="col">Regular</th><th scope="col">Profit Share &amp; Tips</th></tr></thead>
        <tbody>
        @forelse($paid as $person)
            <tr><th scope="row">{{ $person->first()->name ?? 'Unassigned' }}</th><td class="amount">{{ $moneyCell($paidAmount($person->whereNotIn('payout_type',$shareTypes))) }}</td><td class="amount">{{ $moneyCell($paidAmount($person->whereIn('payout_type',$shareTypes))) }}</td></tr>
        @empty
            <tr><td colspan="3">No finalized payroll recorded</td></tr>
        @endforelse
        <tr class="subtotal"><th scope="row">Total</th><td class="amount">{{ $paid->isEmpty()?'—':$moneyCell($paidAmount($monthPay->whereNotIn('payout_type',$shareTypes))) }}</td><td class="amount">{{ $paid->isEmpty()?'—':$moneyCell($paidAmount($monthPay->whereIn('payout_type',$shareTypes))) }}</td></tr>
        </tbody></table>
        <p class="workbook-cell-note">Recorded finalized pay before loan and ledger deductions. Hybrid lines follow their recorded pay type; no invented wage split.</p>
    </div>
    <div class="workbook-expense-grid">
        @foreach($categories as $key=>$label)
            <div class="table workbook-table" role="region" aria-label="{{ $month }} {{ $label }}" tabindex="0">
                <table><thead><tr><th scope="col">{{ $label }}</th><th scope="col">Amount</th></tr></thead><tbody>
                @forelse($items->where('category',$key) as $entry)
                    <tr><th scope="row">{{ $entry['description'] }}</th><td class="amount">{{ $moneyCell($entry['amount']) }}</td></tr>
                @empty
                    <tr><td colspan="2">{{ $expenseRecord?'No itemized entries':'Not entered' }}</td></tr>
                @endforelse
                <tr class="subtotal"><th scope="row">Reconciled total</th><td class="amount">{{ $moneyCell($monthProfit?->$key) }}</td></tr>
                </tbody></table>
            </div>
        @endforeach
    </div>
    <p class="workbook-cell-note">Expense totals follow the existing monthly reconciliation, including any saved payroll classification. Recurring entries are shown for reference even when a month is not confirmed.</p>
</div>
