@php
    $months = $rows->filter(fn($r)=>str_ends_with($r->month,' subtotal'))->keyBy(fn($r)=>substr($r->month,0,7));
    $periods = $businessProfit->filter(fn($r)=>preg_match('/^\d{4}-\d{2}$/',$r->month));
    $complete = $months->isNotEmpty() && $months->every(fn($r)=>$r->missing===0);
    $profitComplete = $periods->isNotEmpty() && $periods->every(fn($r)=>$r->profit!==null);
    $money = fn($v)=>$v===null?'—':('$'.number_format($v,2));
@endphp
<section class="dashboard" aria-label="Profit dashboard">
    <h2>Financial overview</h2>
    <p>Recorded show and eligible marketplace activity. Missing data is not treated as zero; operating profit requires complete payroll and monthly expense inputs.</p>
    <div class="kpis">
        @foreach(['Gross revenue'=>$complete?$months->sum('gross'):null,'Business revenue'=>$complete?$months->sum('business'):null,'Burden collected'=>$complete?$months->sum('burden'):null,'Profit after expenses'=>$profitComplete?$periods->sum('profit'):null] as $label=>$value)
            <div class="kpi"><span>{{ $label }}</span><strong>{{ $money($value) }}</strong></div>
        @endforeach
    </div>
    @foreach(['gross'=>'Revenue after Whatnot fees','business'=>'Business revenue after direct compensation','profit'=>'Profit after monthly expenses'] as $metric=>$label)
        @php
            $values = $periods->map(fn($r)=>['month'=>$r->month,'value'=>$metric==='profit'?$r->profit:($months->get($r->month)?->$metric)]);
            $scale = max(1,$values->max(fn($r)=>abs($r['value']??0)));
        @endphp
        <section class="chart-panel" aria-label="{{ $label }}">
            <h3>{{ $label }}</h3>
            @foreach($values as $entry)
                <div class="chart-row">
                    <span>{{ $entry['month'] }}</span>
                    <div class="track" aria-hidden="true">
                        @if($entry['value']!==null)
                            <span style="width:{{ 100*abs($entry['value'])/$scale }}%;background:{{ $entry['value']<0?'#b42342':'#6941b5' }}"></span>
                        @endif
                    </div>
                    <span class="chart-value">{{ $money($entry['value']) }}</span>
                </div>
            @endforeach
        </section>
    @endforeach
    @php
        $expenseKeys = ['covered_salaries'=>'Covered salaries','covered_expenses'=>'Covered expenses','other_salaries'=>'Other salaries','other_expenses'=>'Other expenses'];
        $expenseComplete = $periods->isNotEmpty() && $periods->every(fn($r)=>collect(array_keys($expenseKeys))->every(fn($k)=>$r->$k!==null));
        $expenseTotals = collect($expenseKeys)->map(fn($label,$key)=>$expenseComplete?$periods->sum($key):null);
        $expenseScale = max(1,$expenseTotals->sum());
        $streamers = $rows->filter(fn($r)=>preg_match('/^\d{4}-\d{2}$/',$r->month))->groupBy('streamer')->map(fn($g)=>$g->every(fn($r)=>$r->business!==null)?$g->sum('business'):null)->sortDesc();
        $streamerScale = max(1,$streamers->map(fn($v)=>abs($v??0))->max());
    @endphp
    <section class="chart-panel" aria-label="Operating expense breakdown">
        <h3>Operating expense breakdown</h3>
        @unless($expenseComplete)<p>Complete monthly expense inputs are required for this comparison.</p>@endunless
        @foreach($expenseKeys as $key=>$label)
            <div style="margin:.8rem 0">
                <div style="display:flex;justify-content:space-between;gap:1rem"><span>{{ $label }}</span><strong>{{ $money($expenseTotals[$key]) }}</strong></div>
                <div class="track" aria-hidden="true">@if($expenseTotals[$key]!==null)<span style="width:{{ 100*$expenseTotals[$key]/$expenseScale }}%;background:#6941b5"></span>@endif</div>
            </div>
        @endforeach
    </section>
    <section class="chart-panel" aria-label="Streamer profitability comparison">
        <h3>Business revenue by streamer</h3>
        <p>Recorded activity grouped by primary streamer or assigned marketplace streamer.</p>
        @forelse($streamers as $name=>$value)
            <div style="margin:.8rem 0">
                <div style="display:flex;justify-content:space-between;gap:1rem"><span>{{ $name }}</span><strong>{{ $money($value) }}</strong></div>
                <div class="track" aria-hidden="true">@if($value!==null)<span style="width:{{ 100*abs($value)/$streamerScale }}%;background:{{ $value<0?'#b42342':'#6941b5' }}"></span>@endif</div>
            </div>
        @empty<p>No finalized streamer records in this period.</p>@endforelse
    </section>
</section>
