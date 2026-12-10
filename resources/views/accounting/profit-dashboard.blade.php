@php
    $months = $rows->filter(fn($r)=>str_ends_with($r->month,' subtotal'))->keyBy(fn($r)=>substr($r->month,0,7));
    $periods = $businessProfit->filter(fn($r)=>preg_match('/^\d{4}-\d{2}$/',$r->month));
    $sumKnown = fn($group,$key)=>$group->isNotEmpty() && $group->every(fn($r)=>$r->$key!==null) ? $group->sum($key) : null;
    $money = fn($v)=>$v===null?'—':('$'.number_format($v,2));
    $expenseKeys = ['covered_salaries'=>'Salaries Included','covered_expenses'=>'Expenses Included','other_salaries'=>'Other Salaries','other_expenses'=>'Other Expenses'];
    $expenseTotals = collect($expenseKeys)->map(fn($label,$key)=>$sumKnown($periods,$key));
    $expenseTotal = $expenseTotals->contains(fn($value)=>$value===null) ? null : $expenseTotals->sum();
    $streamers = $rows->filter(fn($r)=>preg_match('/^\d{4}-\d{2}$/',$r->month))->groupBy('streamer')->map(fn($g)=>['gross'=>$sumKnown($g,'gross'),'net'=>$sumKnown($g,'basis'),'business'=>$sumKnown($g,'business')])->sortByDesc('business');
    $priorMonths = collect($comparison['rows'] ?? [])->filter(fn($r)=>str_ends_with($r->month,' subtotal'));
    $priorPeriods = collect($comparison['profit'] ?? [])->filter(fn($r)=>preg_match('/^\d{4}-\d{2}$/',$r->month));
    $previousValues = [$sumKnown($priorMonths,'gross'),$sumKnown($priorMonths,'basis'),$sumKnown($priorMonths,'cost'),$sumKnown($priorPeriods,'recorded_compensation'),$sumKnown($priorPeriods,'profit')];
    $cards = [
        ['Gross Revenue',$sumKnown($months,'gross'),'heroicon-o-chart-bar','violet'],
        ['Net Revenue',$sumKnown($months,'basis'),'heroicon-o-currency-dollar','violet'],
        ['Product Cost',$sumKnown($months,'cost'),'heroicon-o-cube','blue'],
        ['Payroll Before Deductions',$sumKnown($periods,'recorded_compensation'),'heroicon-o-users','violet'],
        ['Profit / Loss',$sumKnown($periods,'profit'),'heroicon-o-arrow-trending-up','green'],
    ];
@endphp
<section class="dashboard" aria-label="Financial overview">
    <div class="kpis">
        @foreach($cards as $cardIndex=>[$label,$value,$icon,$tone])
            @php
                $prior = $previousValues[$cardIndex];
                $delta = $value !== null && $prior !== null && $prior != 0 ? 100*($value-$prior)/abs($prior) : null;
            @endphp
            <div class="kpi kpi-{{ $tone }}">
                <span class="report-icon"><x-filament::icon :icon="$icon" class="h-5 w-5" /></span>
                <div><span class="kpi-label">{{ $label }}</span><strong>{{ $money($value) }}</strong>@if($comparison)
                    <small class="comparison-value">{{ $delta===null?'Comparison unavailable':(($delta>0?'+':'').number_format($delta,1).'% vs prior period') }}</small>
                @else
                    <small>{{ $value===null?'Awaiting complete data':'Selected period' }}</small>
                @endif</div>
            </div>
        @endforeach
    </div>
    <div class="report-grid">
        <section class="chart-panel">
            <div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-square-3-stack-3d" class="h-5 w-5" /></span><div><h3>Operating Expense Breakdown</h3><small>Monthly salaries and operating expenses</small></div><div class="expense-total"><small>Total expenses</small><strong>{{ $money($expenseTotal) }}</strong></div></div>
            @if($expenseTotal===null)<p class="empty-note">Complete expense inputs are required for a final total.</p>@endif
            @foreach($expenseKeys as $key=>$label)
                @php($amount = $expenseTotals[$key])
                <div class="expense-line"><span>{{ $label }}</span><div class="track" aria-hidden="true">@if($amount!==null && $expenseTotal>0)<span style="width:{{ max(0,min(100,100*$amount/$expenseTotal)) }}%"></span>@endif</div><strong>{{ $money($amount) }}</strong></div>
            @endforeach
        </section>
        <section class="chart-panel">
            <div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-users" class="h-5 w-5" /></span><div><h3>Business Revenue by Streamer</h3><small>Revenue grouped by streamer</small></div></div>
            @if($streamers->isEmpty())
                <p class="empty-note">No streamer records in this period. Select another business or date range.</p>
            @else
                <div class="table"><table><thead><tr><th>Streamer</th><th>Gross Rev</th><th>Net Rev</th><th>Bus Rev</th></tr></thead><tbody>
                @foreach($streamers as $name=>$values)
                    <tr><th scope="row">{{ $name }}</th><td class="amount">{{ $money($values['gross']) }}</td><td class="amount">{{ $money($values['net']) }}</td><td class="amount">{{ $money($values['business']) }}</td></tr>
                @endforeach
                </tbody></table></div>
            @endif
        </section>
    </div>
</section>
