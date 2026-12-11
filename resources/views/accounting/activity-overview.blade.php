@php
    $loanMode = $report === 'loans';
    $records = $rows;
    $metrics = match($report) {
        'sales' => ['gross'=>'Customer Gross','fees'=>'Whatnot Fees','net'=>'Estimated Whatnot Net','settled'=>'Completed Earnings','tips'=>'Recorded Tips'],
        'payroll' => ['compensation'=>'Pay Before Deductions','net'=>'Net Payout','tips'=>'Included Tips','loan'=>'Loan Deductions','ledger'=>'Ledger Deductions'],
        'loans' => ['current_balance'=>'Current Balance','period_total_payments'=>'Period Payments','period_payroll_payments'=>'Payroll Deductions','period_manual_payments'=>'Manual Payments','lifetime_recorded_payments'=>'Lifetime Payments'],
    };
    $known = fn($group,$key) => $group->filter(fn($row)=>data_get($row,$key)!==null);
    $format = fn($value)=>$value===null?'—':\App\Support\AccountingDisplay::money($value);
    $groupKey = $report==='sales'?'source':($report==='payroll'?'type':'current_status');
    $groups = $records->groupBy(fn($row)=>data_get($row,$groupKey) ?? 'Unknown');
    $primaryMetric = array_key_first($metrics);
    $groupTotals = $groups->map(fn($group)=>$known($group,$primaryMetric)->isEmpty()?null:$known($group,$primaryMetric)->sum($primaryMetric));
    $scale = max(1,$groupTotals->filter(fn($v)=>$v!==null)->map(fn($v)=>abs($v))->max() ?? 0);
    $dateKey = $report==='sales'?'date':'until';
    $months = $loanMode ? collect() : $records->groupBy(fn($row)=>substr((string)data_get($row,$dateKey),0,7))->sortKeys();
@endphp
<section class="accounting-activity-overview" aria-label="Report overview">
    <div class="accounting-kpi-grid">
        <div class="accounting-metric"><span class="accounting-metric-icon"><x-filament::icon icon="heroicon-o-list-bullet" /></span><div><small>{{ $loanMode?'Loans':'Recorded lines' }}</small><strong>{{ number_format($records->count()) }}</strong><span>Selected records</span></div></div>
        @foreach($metrics as $key=>$label)
            @php
$available = $known($records,$key);
@endphp
            <div class="accounting-metric"><span class="accounting-metric-icon"><x-filament::icon icon="heroicon-o-currency-dollar" /></span><div><small>{{ $label }}</small><strong>{{ $format($available->isEmpty()?null:$available->sum($key)) }}</strong><span>{{ $available->count() < $records->count() ? 'Recorded amounts only · '.$available->count().'/'.$records->count().' lines' : 'Recorded amounts' }}</span></div></div>
        @endforeach
    </div>
    <div class="accounting-overview-grid">
        <section class="accounting-summary-card">
            <h3>{{ $loanMode?'Repayment composition':($report==='sales'?'Monthly sales':'Monthly payroll') }}</h3>
            @if($loanMode)
                @foreach(['period_payroll_payments'=>'Payroll deductions','period_manual_payments'=>'Manual payments','period_other_payments'=>'Other payments'] as $key=>$label)
                    @php
$available = $known($records,$key);
@endphp
                    <div class="accounting-breakdown-row"><span>{{ $label }}</span><strong>{{ $format($available->isEmpty()?null:$available->sum($key)) }}</strong></div>
                @endforeach
            @else
                <div class="table" role="region" aria-label="Monthly recorded amounts" tabindex="0"><table><thead><tr><th>Month</th><th>{{ $metrics[$primaryMetric] }}</th><th>{{ $metrics['net'] }}</th></tr></thead><tbody>
                @forelse($months as $month=>$group)
                    <tr><th scope="row">{{ $month }}</th>@foreach([$primaryMetric,'net'] as $key)@php
$available = $known($group,$key);
@endphp<td class="amount">{{ $format($available->isEmpty()?null:$available->sum($key)) }} @if($available->count()<$group->count())<small>partial</small>@endif</td>@endforeach</tr>
                @empty<tr><td colspan="3">No recorded activity.</td></tr>@endforelse
                </tbody></table></div>
            @endif
        </section>
        <section class="accounting-summary-card">
            <h3>{{ $report==='sales'?'Revenue by source':($loanMode?'Current balance by status':'Compensation by type') }}</h3>
            @forelse($groupTotals as $name=>$value)
                <div class="accounting-breakdown-row"><span>{{ str($name)->headline() }}</span><strong>{{ $format($value) }}</strong></div>
                <div class="accounting-breakdown-track" aria-hidden="true"><i style="width:{{ $value===null?0:min(100,abs($value)/$scale*100) }}%"></i></div>
            @empty<p>No recorded activity.</p>@endforelse
            <p class="report-note">Recorded amounts only; unavailable values are not estimated.</p>
        </section>
    </div>
</section>
