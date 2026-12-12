@php
    $chartMonths = $businessProfit->filter(fn($r)=>preg_match('/^\d{4}-\d{2}$/',$r->month))->values();
    $chartRevenue = $rows->filter(fn($r)=>str_ends_with($r->month,' subtotal'))->keyBy(fn($r)=>substr($r->month,0,7));
    $series = $chartMonths->map(fn($r)=>[
        'label'=>\Illuminate\Support\Carbon::parse($r->month.'-01')->format('M y'),
        'bar'=>$chartKind==='revenue' ? $chartRevenue->get($r->month)?->gross : null,
        'line'=>$chartKind==='revenue' ? $chartRevenue->get($r->month)?->basis : $r->profit,
    ]);
    $values = $series->flatMap(fn($r)=>[$r['bar'],$r['line']])->filter(fn($v)=>$v!==null);
    $high = max(0,(float)$values->max());
    $low = min(0,(float)$values->min());
    if($high===$low) $high=$low+1;
    $span = $high-$low;
    $width = max(360,64+count($series)*42);
    $step = ($width-76)/max(1,count($series));
    $y = fn($v)=>16+($high-$v)/$span*126;
    $x = fn($i)=>56+($i+.5)*$step;
    $formatAxis = fn($v)=>'$'.(abs($v)>=1000 ? number_format($v/1000,1).'k' : number_format($v,0));
@endphp
<div class="monthly-chart">
    @if($values->isEmpty())
        <p class="empty-note">{{ $chartKind==='profit' ? 'Profit / Loss will appear here when the required financial inputs are complete.' : 'No revenue figures available for this period.' }}</p>
    @else
        <div class="chart-legend">
            @if($chartKind==='revenue')<span><i class="legend-bar"></i>Gross Rev</span><span><i class="legend-line"></i>Net Rev</span>
            @else<span><i class="legend-profit"></i>Profit / Loss</span>@endif
        </div>
        <div class="chart-scroll">
        <svg viewBox="0 0 {{ $width }} 172" role="img" aria-label="{{ $chartKind==='revenue'?'Monthly gross and net revenue':'Monthly profit and loss' }}. Exact amounts are in the table below." style="width:100%;min-width:{{ min($width,620) }}px;max-height:230px">
            @foreach(range(0,4) as $tick)
                @php
                    $axisValue = $high-$span*$tick/4;
                @endphp
                <line x1="54" x2="{{ $width-12 }}" y1="{{ $y($axisValue) }}" y2="{{ $y($axisValue) }}" stroke="currentColor" opacity=".12"/>
                <text x="49" y="{{ $y($axisValue)+3 }}" text-anchor="end" font-size="9" fill="currentColor">{{ $formatAxis($axisValue) }}</text>
            @endforeach
            @foreach($series as $i=>$point)
                @if($point['bar']!==null)
                    <rect x="{{ $x($i)-min(13,$step*.32) }}" y="{{ min($y(0),$y($point['bar'])) }}" width="{{ min(26,$step*.64) }}" height="{{ abs($y(0)-$y($point['bar'])) }}" rx="3" fill="#ad83e5" opacity=".75"><title>{{ $point['label'] }}: Gross Rev {{ number_format($point['bar'],2) }}</title></rect>
                @endif
                @if($point['line']!==null)
                    @if($i>0 && $series[$i-1]['line']!==null)
                        <line x1="{{ $x($i-1) }}" x2="{{ $x($i) }}" y1="{{ $y($series[$i-1]['line']) }}" y2="{{ $y($point['line']) }}" stroke="{{ $chartKind==='profit'?'#16a34a':'#7932be' }}" stroke-width="2.5"/>
                    @endif
                    <circle cx="{{ $x($i) }}" cy="{{ $y($point['line']) }}" r="3.5" fill="{{ $chartKind==='profit'?'#16a34a':'#7932be' }}"><title>{{ $point['label'] }}: {{ number_format($point['line'],2) }}</title></circle>
                @endif
                @if(count($series)<=12 || $i%ceil(count($series)/12)===0)
                    <text x="{{ $x($i) }}" y="158" font-size="9" text-anchor="middle" fill="currentColor">{{ $point['label'] }}</text>
                @endif
            @endforeach
        </svg>
        </div>
    @endif
</div>
