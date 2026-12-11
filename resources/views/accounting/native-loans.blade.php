<nav class="accounting-tabs" aria-label="Accounting reports">
    @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loans'] as $tab=>$label)
        <a @if($tab==='loans') aria-current="page" @endif href="{{ route('filament.admin.pages.accounting-reports',['report'=>$tab,'business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']]) }}">{{ $label }}</a>
    @endforeach
</nav>
@include('accounting.report-heading', ['report' => 'loans'])
<form class="filters" method="get" action="{{ route('filament.admin.pages.accounting-reports') }}">
    <input type="hidden" name="report" value="loans">
    <label>Business<select name="business" required>@foreach($businesses as $id=>$name)<option value="{{ $id }}" @selected((int)$id===$businessId)>{{ $name }}</option>@endforeach</select></label>
    <label>From<input type="date" name="from" value="{{ $filters['from'] }}" required></label>
    <label>Through<input type="date" name="until" value="{{ $filters['until'] }}" required></label>
    <button type="submit">Apply filters</button>
    <div class="accounting-export-actions" role="group" aria-label="Export loan report">
        @foreach(['csv'=>'CSV','xlsx'=>'Excel','pdf'=>'PDF'] as $format=>$label)
            <button type="submit" class="secondary" formaction="{{ route('accounting.loans.download') }}" name="format" value="{{ $format }}">{{ $label }}</button>
        @endforeach
    </div>
</form>
<div class="vxr-stats" style="grid-template-columns:repeat(auto-fit,minmax(180px,1fr))">
    <x-vxr.stat label="Current balance" :value="'$'.number_format($rows->sum('current_balance'),2)" icon="heroicon-o-banknotes"/>
    <x-vxr.stat label="Period payments" :value="'$'.number_format($rows->sum('period_total_payments'),2)" icon="heroicon-o-currency-dollar"/>
    <x-vxr.stat label="Payroll deductions" :value="'$'.number_format($rows->sum('period_payroll_payments'),2)" icon="heroicon-o-users"/>
</div>
<section class="workbook-panel">
    <h2>Loan details</h2>
    <p class="report-note">Balances reflect current records. Dates filter payments, not historical balances.</p>
    <div class="table" role="region" aria-label="Loan results" tabindex="0"><table><thead><tr>@foreach($columns as $heading)<th scope="col">{{ $heading }}</th>@endforeach</tr></thead><tbody>
    @forelse($rows as $row)
        <tr>@foreach($columns as $key=>$heading)<td @class(['amount'=>$loop->index>=5])>{{ $key==='current_status' ? str($row[$key])->headline() : ($row[$key] ?? '—') }}</td>@endforeach</tr>
    @empty
        <tr><td colspan="{{ count($columns) }}">No loans found for this business.</td></tr>
    @endforelse
    </tbody></table></div>
</section>
