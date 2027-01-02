@php
    $months = $rows->filter(fn($r)=>str_ends_with($r->month,' subtotal'))->keyBy(fn($r)=>substr($r->month,0,7));
    $periods = $businessProfit->filter(fn($r)=>preg_match('/^\d{4}-\d{2}$/',$r->month));
    $completePeriods = $periods->filter(fn($period) => $period->profit !== null)->count();
    $incompletePeriods = $periods->count() - $completePeriods;
    $sumKnown = fn($group,$key)=>$group->isNotEmpty() && $group->every(fn($r)=>$r->$key!==null) ? $group->sum($key) : null;
    $money = fn($v)=>$v===null?'—':('$'.number_format($v,2));
    $expenseKeys = ['covered_salaries'=>'Salaries Included','covered_expenses'=>'Expenses Included','other_salaries'=>'Other Salaries','other_expenses'=>'Other Expenses','inventory_promotion'=>'Promotions','inventory_donation'=>'Donations'];
    $expenseTotals = collect($expenseKeys)->map(fn($label,$key)=>$sumKnown($periods,$key));
    $expenseTotal = $expenseTotals->contains(fn($value)=>$value===null) ? null : $expenseTotals->sum();
    $streamers = $rows->filter(fn($r)=>preg_match('/^\d{4}-\d{2}$/',$r->month))->groupBy('streamer')->map(fn($g)=>['gross'=>$sumKnown($g,'gross'),'net'=>$sumKnown($g,'basis'),'business'=>$sumKnown($g,'business')])->sortByDesc('business');
    $priorMonths = collect($comparison['rows'] ?? [])->filter(fn($r)=>str_ends_with($r->month,' subtotal'));
    $priorPeriods = collect($comparison['profit'] ?? [])->filter(fn($r)=>preg_match('/^\d{4}-\d{2}$/',$r->month));
    $previousValues = [$sumKnown($priorMonths,'gross'),$sumKnown($priorMonths,'basis'),$sumKnown($priorMonths,'cost'),$sumKnown($priorPeriods,'recorded_compensation'),$sumKnown($priorPeriods,'profit')];
    $priorExpenseValues = collect($expenseKeys)->map(fn($label,$key)=>$sumKnown($priorPeriods,$key));
    $previousValues[] = $priorExpenseValues->contains(fn($value)=>$value===null) ? null : $priorExpenseValues->sum();
    $cards = [
        ['Gross Revenue',$sumKnown($months,'gross'),'heroicon-o-chart-bar','violet'],
        ['Net Revenue',$sumKnown($months,'basis'),'heroicon-o-currency-dollar','violet'],
        ['Product Cost',$sumKnown($months,'cost'),'heroicon-o-cube','blue'],
        ['Payroll Before Deductions',$sumKnown($periods,'recorded_compensation'),'heroicon-o-users','violet'],
        ['Profit / Loss',$sumKnown($periods,'profit'),'heroicon-o-arrow-trending-up','green'],
        ['Operating Expenses',$expenseTotal,'heroicon-o-receipt-percent','violet'],
    ];
@endphp
<section class="dashboard" aria-label="Financial overview">
    <div class="vxr-stats accounting-stats">
        @foreach($cards as $cardIndex=>[$label,$value,$icon,$tone])
            @php
                $prior = $previousValues[$cardIndex];
                $delta = $value !== null && $prior !== null && $prior != 0 ? 100*($value-$prior)/abs($prior) : null;
            @endphp
            <x-vxr.stat :label="$label" :value="$money($value)" :icon="$icon" :tone="$tone==='green'?'ok':'accent'" :delta="$delta" :invert="in_array($cardIndex,[2,3,5],true)" delta-note="vs previous period" :note="$value===null?'Awaiting complete data':($comparison?'Comparison unavailable':'Selected period')" :value-class="$value===null?'vxr-val-muted':($cardIndex===4?($value<0?'vxr-val-bad':'vxr-val-ok'):'')" />
        @endforeach
    </div>
    @if($incompletePeriods > 0)
        <div class="accounting-profit-review">
            <div>
                <strong>{{ trans_choice('{1} :count month needs review|[2,*] :count months need review', $incompletePeriods, ['count' => $incompletePeriods]) }}</strong>
                <p>{{ $completePeriods }} of {{ $periods->count() }} months have a recorded profit or loss. Open the monthly breakdown to see which inputs are missing.</p>
            </div>
            <a href="#monthly-profit-loss">Review monthly profit</a>
        </div>
    @endif
    <div class="accounting-profit-layout">
        <section class="chart-panel accounting-period-comparison">
            <div class="panel-heading"><div><h3>Profit &amp; Loss · Period comparison</h3><small>Recorded workbook totals; incomplete inputs remain unavailable.</small></div></div>
            <div class="table" role="region" aria-label="Period comparison" tabindex="0"><table><thead><tr><th scope="col">Financial measure</th><th scope="col">Current period</th><th scope="col">Prior period</th><th scope="col">Change ($)</th><th scope="col">Change (%)</th></tr></thead><tbody>
            @foreach($cards as $index=>[$label,$value,$icon,$tone])
                @php
                    $priorValue = $previousValues[$index];
                    $change = $value !== null && $priorValue !== null ? $value - $priorValue : null;
                @endphp
                <tr @class(['subtotal'=>$index===4])><th scope="row">{{ $label }}</th><td class="amount">{{ $money($value) }}</td><td class="amount">{{ $money($priorValue) }}</td><td class="amount">{{ $money($change) }}</td><td class="amount">{{ $change !== null && $priorValue != 0 ? number_format(100*$change/abs($priorValue),2).'%' : '—' }}</td></tr>
            @endforeach
            </tbody></table></div>
        </section>
        <section class="chart-panel"><div class="panel-heading"><h3>Current period summary</h3></div>
            @foreach($cards as $index=>[$label,$value,$icon,$tone])
                <div @class(['accounting-breakdown-row','accounting-profit-total'=>$index===4])><span>{{ $label }}</span><strong>{{ $money($value) }}</strong></div>
            @endforeach
        </section>
    </div>
    <div class="report-grid accounting-visuals">
        <section class="chart-panel vxr-card">
            <div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-chart-bar" class="h-5 w-5" /></span><div><h3>Revenue Trend</h3><small>Monthly gross and net revenue</small></div></div>
            @include('accounting.monthly-chart',['chartKind'=>'revenue'])
        </section>
        <section class="chart-panel vxr-card">
            <div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-arrow-trending-up" class="h-5 w-5" /></span><div><h3>Profit / Loss Trend</h3><small>Completed monthly results</small></div></div>
            @include('accounting.monthly-chart',['chartKind'=>'profit'])
        </section>
        <section class="chart-panel vxr-card">
            <div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-square-3-stack-3d" class="h-5 w-5" /></span><div><h3>Operating Expense Breakdown</h3><small>Monthly salaries and operating expenses</small></div><div class="expense-total"><small>Total expenses</small><strong>{{ $money($expenseTotal) }}</strong></div></div>
            @if($expenseTotal===null)<p class="empty-note">Complete expense inputs are required for a final total.</p>@endif
            @foreach($expenseKeys as $key=>$label)
                @php
                    $amount = $expenseTotals[$key];
                @endphp
                <div class="expense-line"><span>{{ $label }}</span><div class="track" aria-hidden="true">@if($amount!==null && $expenseTotal>0)<span style="width:{{ max(0,min(100,100*$amount/$expenseTotal)) }}%"></span>@endif</div><strong>{{ $money($amount) }}</strong></div>
            @endforeach
        </section>
        <section class="chart-panel vxr-card">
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
