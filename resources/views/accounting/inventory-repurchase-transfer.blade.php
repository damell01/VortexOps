@if($repurchase)
<section class="vxw-card" aria-label="Inventory repurchase transfer">
    <div class="vxw-card-head">
        <div><h3 class="vxw-h2">{{ $repurchase['label'] }} — Inventory repurchase</h3><p class="vxw-meta">{{ $repurchase['shows'] }} of {{ $repurchase['expected_shows'] }} shows reconciled</p></div>
        <span class="vxw-pill vxw-pill--accent">{{ $repurchase['problems'] ? 'Review required' : ($repurchase['provisional'] ? 'Provisional' : 'Reconstructed from recorded inputs') }}</span>
    </div>
    <div class="vxw-card-body">
        @if($repurchase['problems'])
            <p class="vxw-meta mb-3">Available amounts only (partial totals): earnings {{ $repurchase['known_net'] }}/{{ $repurchase['expected_shows'] }}, product costs {{ $repurchase['known_cost'] }}/{{ $repurchase['expected_shows'] }}, compensation {{ $repurchase['known_pay'] }}/{{ $repurchase['expected_shows'] }}. Missing values are not zero.</p>
        @endif
        <div class="grid gap-3 sm:grid-cols-3">
            @foreach(['product_cost'=>'Product cost returned','business_revenue'=>'Business revenue','transfer'=>'Calculated business payout'] as $key=>$label)
                <div class="vxw-stat"><div class="vxw-stat-label">{{ $label }}</div><div class="vxw-stat-value">{{ \App\Support\AccountingDisplay::money($repurchase[$key]) }}</div></div>
            @endforeach
        </div>
        <dl class="vxw-dl mt-3">
            @foreach(['net'=>'Whatnot net sales','cost'=>'Product cost','wages'=>'Hourly and shipment pay','share'=>'Profit share','other'=>'Other show compensation','pay'=>'Total show compensation','burden'=>'Recorded burden deducted once','ledger'=>'Business-borne ledger charges (signed)'] as $key=>$label)
                <div><dt>{{ $label }}</dt><dd>{{ \App\Support\AccountingDisplay::money(in_array($key,['wages','share','other','pay'],true) && !$repurchase['known_pay'] && !$repurchase['pay'] ? null : $repurchase[$key==='cost'?'product_cost':$key]) }}</dd></div>
            @endforeach
        </dl>
        @if($repurchase['problems'])
            <div class="vxw-alert vxw-alert--warn mt-3"><strong>Do not use as a bank transfer yet.</strong></div>
            <details class="mt-3">
                <summary class="vxw-meta cursor-pointer font-semibold">{{ count($repurchase['problems']) }} show issues · Review shows</summary>
                <div class="mt-2 space-y-2" style="max-height:320px;overflow:auto">
                    @foreach($repurchase['problem_shows'] ?? [] as $problem)
                        <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-3">
                            <div class="text-sm font-semibold">{{ $problem['title'] }}</div>
                            <p class="vxw-meta mt-1">{{ $problem['message'] }}</p>
                            @if($problem['id'])
                                <a class="text-sm font-semibold text-primary-600 dark:text-primary-400 underline" href="{{ \App\Filament\Resources\ShowResource::getUrl('view', ['record' => $problem['id']]) }}" target="_blank" rel="noopener">Open show #{{ $problem['id'] }} ↗</a>
                            @endif
                        </div>
                    @endforeach
                    @if(empty($repurchase['problem_shows']))
                        @foreach($repurchase['problems'] as $problem)<p class="vxw-meta">{{ $problem }}</p>@endforeach
                    @endif
                </div>
            </details>
        @endif
        @if($repurchase['estimated_net'])
            <p class="vxw-meta mt-3">Earnings for {{ $repurchase['estimated_net'] }} of {{ $repurchase['known_net'] }} shows with amounts are estimated. Do not use these totals for a bank transfer until Whatnot records Completed Earnings.</p>
        @endif
        @if(!$repurchase['problems'] && $repurchase['compensation_provisional'])
            <p class="vxw-meta mt-3">Draft or unfinalized compensation is included. Verify all pay runs before transferring funds.</p>
        @endif
        <p class="vxw-meta mt-3">Business revenue = net earnings − product cost − recorded burden − show compensation − business-borne ledger charges. Calculated payout = product cost + business revenue. Personal tips, ledger deductions, loans and the separate burden allowance are not deducted again. This is a reconstruction, not a payment record; paid-to-date and outstanding bank balance are not recorded here. Do not add it to the overall business transfer.</p>
    </div>
</section>
@endif
