@php
    $reportNames = ['profit' => 'Totals / Profit', 'sales' => 'Sales', 'payroll' => 'Payroll', 'loans' => 'Loans'];
    $reportSummaries = [
        'profit' => 'Review revenue, operating costs, and profit for the selected period.',
        'sales' => 'Review livestream earnings and Marketplace sales.',
        'payroll' => 'Review finalized compensation by pay period.',
        'loans' => 'Review current balances and payments recorded in the selected period.',
    ];
@endphp
<div class="accounting-report-heading">
    <div>
        @if(($headingLevel ?? null) === 'h1')
            <h1>{{ $reportNames[$report] }}</h1>
        @else
            <h2>{{ $reportNames[$report] }}</h2>
        @endif
        <p>{{ $reportSummaries[$report] }}</p>
    </div>
    @if($businessId && isset($businesses[$businessId]))
        <div class="accounting-report-period">
            <strong>{{ $businesses[$businessId] }}</strong>
            <span>{{ \Illuminate\Support\Carbon::parse($filters['from'])->format('M j, Y') }} – {{ \Illuminate\Support\Carbon::parse($filters['until'])->format('M j, Y') }}</span>
        </div>
    @endif
</div>
