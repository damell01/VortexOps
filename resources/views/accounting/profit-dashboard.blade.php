@php
    $months = $rows->filter(fn($r)=>str_ends_with($r->month,' subtotal'))->keyBy(fn($r)=>substr($r->month,0,7));
    $periods = $businessProfit->filter(fn($r)=>preg_match('/^\d{4}-\d{2}$/',$r->month));
    $complete = $months->isNotEmpty() && $months->every(fn($r)=>$r->missing===0);
    $profitComplete = $periods->isNotEmpty() && $periods->every(fn($r)=>$r->profit!==null);
    $money = fn($v)=>$v===null?'—':('$'.number_format($v,2));
@endphp
<section class="dashboard" aria-label="Profit dashboard">
    <h2>Financial overview</h2>
    <p>Recorded finalized profit-share activity. Missing data is not treated as zero. Full operating profit is not yet available for mixed compensation.</p>
    <div class="kpis">
        @foreach(['Gross revenue'=>$complete?$months->sum('gross'):null,'Business revenue'=>$complete?$months->sum('business'):null,'Burden collected'=>$complete?$months->sum('burden'):null,'Profit after expenses'=>$profitComplete?$periods->sum('profit'):null] as $label=>$value)
            <div class="kpi"><span>{{ $label }}</span><strong>{{ $money($value) }}</strong></div>
        @endforeach
    </div>
    @foreach(['gross'=>'Revenue after Whatnot fees','business'=>'Business revenue after profit share','profit'=>'Profit after monthly expenses'] as $metric=>$label)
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
</section>
