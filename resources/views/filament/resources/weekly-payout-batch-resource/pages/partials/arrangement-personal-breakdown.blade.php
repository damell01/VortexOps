@php
    $personal = \App\Support\PayRunPersonalBreakdown::forLines($rows);
    $adjusted = fn ($value) => ($value < 0 ? '−' : '') . '$' . number_format(abs($value), 2);
@endphp
<section class="col-span-full" data-vx-arrangement-person-breakdown>
    <h4 class="font-semibold mb-2">Personal payroll breakdown</h4>
    <div class="vx-person-kpis">
        @foreach(['hourly'=>'Hourly pay','shipping'=>'Shipping pay','share'=>'Profit share','allowance'=>'Weekly burden allowance','marketplace'=>'Marketplace pay','combined'=>'Combined / other pay','tips'=>'Tips included'] as $key => $label)
            @if($personal[$key] != 0 || in_array($key,['hourly','shipping','share','allowance','tips'],true))
                <div class="vx-person-kpi"><div class="vxw-fig-label">{{ $label }}</div><strong>{{ $adjusted($personal[$key]) }}</strong></div>
            @endif
        @endforeach
        <div class="vx-person-kpi"><div class="vxw-fig-label">{{ $loanPreview !== null ? 'Expected loan withholding' : 'Loan withholding' }}</div><strong>{{ $adjusted(-$personLoan) }}</strong></div>
        <div class="vx-person-kpi"><div class="vxw-fig-label">Signed payroll ledger corrections</div><strong>{{ $adjusted(-$personLedger) }}</strong></div>
        <div class="vx-person-kpi"><div class="vxw-fig-label">{{ $loanPreview !== null ? 'Expected net pay' : 'Recorded net pay' }}</div><strong>{{ $adjusted($personNet) }}</strong></div>
    </div>
    @if($personal['combined'] != 0)
        <p class="vxw-meta">Combined pay includes lines without a verified saved hourly/shipping split; no amounts have been estimated or counted twice.</p>
    @endif
    @if($personal['basis_burden'] != 0)
        <p class="vxw-meta"><strong>Burden in recorded share basis: {{ $adjusted($personal['basis_burden']) }}</strong> (informational; not subtracted again from net pay).</p>
    @endif
    <p class="vxw-meta">Weekly burden reduces the selected show's share basis. The equal allowance is a separately recorded personal pay line. Business repurchase totals do not form part of personal payroll.</p>
</section>
