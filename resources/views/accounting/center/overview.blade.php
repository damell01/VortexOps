@php
    $money = fn ($value) => \App\Support\AccountingDisplay::money($value);
    $percent = fn ($value) => $value === null ? '—' : number_format((float) $value, 2).'%';
    $hours = fn ($value) => $value === null ? '—' : number_format((float) $value, 2);
    $scope = ['business' => $businessId, 'from' => $filters['from'], 'until' => $filters['until']];
    $total = $overview['total'] ?? null;
    $profit = $overview['profit'] ?? null;
    $profitValue = $profit['profit'] ?? null;
@endphp
<section class="vx-center" aria-labelledby="center-overview-title">
    <div class="center-head">
        <div>
            <h2 id="center-overview-title">Overview</h2>
            <p>{{ $businesses[$businessId] ?? '' }} · {{ \Illuminate\Support\Carbon::parse($filters['from'])->format('M j, Y') }} – {{ \Illuminate\Support\Carbon::parse($filters['until'])->format('M j, Y') }}. — means a figure is not available until its inputs are recorded.</p>
        </div>
    </div>
    @include('accounting.center.filters')

    <div class="stat-strip" aria-label="Business totals">
        <div><span>Gross Rev</span><strong>{{ $money($total['gross'] ?? null) }}</strong></div>
        <div><span>Product Cost</span><strong>{{ $money($total['cost'] ?? null) }}</strong></div>
        <div><span>Burden Rate</span><strong>{{ $money($total['burden'] ?? null) }}</strong></div>
        <div><span>Net Rev</span><strong>{{ $money($total['basis'] ?? null) }}</strong></div>
        <div><span>Compensation</span><strong>{{ $money($total['compensation'] ?? null) }}</strong></div>
        <div><span>Bus Rev</span><strong>{{ $money($total['business'] ?? null) }}</strong></div>
        <div @class(['is-profit' => $profitValue !== null && $profitValue >= 0, 'is-loss' => $profitValue !== null && $profitValue < 0])><span>Profit / Loss</span><strong>{{ $money($profitValue) }}</strong></div>
        <div><span>Net Profit Margin</span><strong>{{ $percent($total['margin'] ?? null) }}</strong></div>
        <div><span>Hours Streamed</span><strong>{{ $hours($total['hours'] ?? null) }}</strong></div>
    </div>

    <div class="center-grid">
        <section class="panel" aria-labelledby="center-flow-title">
            <h3 id="center-flow-title">Revenue breakdown <small>selected period</small></h3>
            <div class="flow">
                <div><span>Gross Rev</span><strong>{{ $money($total['gross'] ?? null) }}</strong></div>
                <div><span><span class="op">−</span>Product Cost</span><strong>{{ $money($total['cost'] ?? null) }}</strong></div>
                <div><span><span class="op">−</span>Burden Rate</span><strong>{{ $money($total['burden'] ?? null) }}</strong></div>
                <div class="result"><span><span class="op">=</span>Net Rev</span><strong>{{ $money($total['basis'] ?? null) }}</strong></div>
                <div><span><span class="op">−</span>Compensation</span><strong>{{ $money($total['compensation'] ?? null) }}</strong></div>
                <div class="result"><span><span class="op">=</span>Bus Rev</span><strong>{{ $money($total['business'] ?? null) }}</strong></div>
                <div><span><span class="op">+</span>Burden Rate Balance</span><strong>{{ $money($profit['burden_balance'] ?? null) }}</strong></div>
                <div><span><span class="op">−</span>Other Salaries</span><strong>{{ $money($profit['other_salaries'] ?? null) }}</strong></div>
                <div><span><span class="op">−</span>Other Expenses</span><strong>{{ $money($profit['other_expenses'] ?? null) }}</strong></div>
                <div><span>− Promotions</span><strong>{{ $money($profit['inventory_promotion'] ?? null) }}</strong></div>
                <div><span>− Donations</span><strong>{{ $money($profit['inventory_donation'] ?? null) }}</strong></div>
                <div class="result"><span><span class="op">=</span>Profit / Loss</span><strong @class(['neg' => $profitValue !== null && $profitValue < 0])>{{ $money($profitValue) }}</strong></div>
            </div>
            <p class="note">Burden Rate Balance is the burden collected less Salaries Included and Expenses Included. Profit is shown for complete months with recorded expenses and finalized payroll.@if($profit && !$profit['complete']) Some months in this period are incomplete.@endif</p>
        </section>

        <section class="panel" aria-labelledby="center-months-title">
            <h3 id="center-months-title">Profit / Loss by month</h3>
            @if(($overview['months'] ?? collect())->isEmpty())
                <p class="empty">No months in this period.</p>
            @else
                <div class="ctable"><table>
                    <thead><tr><th class="text" scope="col">Month</th><th scope="col">Gross Rev</th><th scope="col">Bus Rev</th><th scope="col">Burden Rate</th><th scope="col">Salaries Included</th><th scope="col">Other Salaries</th><th scope="col">Expenses Included</th><th scope="col">Other Expenses</th><th scope="col">Promotions</th><th scope="col">Donations</th><th scope="col">Burden Rate Balance</th><th scope="col">Profit / Loss</th><th class="text" scope="col">Status</th></tr></thead>
                    <tbody>
                    @foreach($overview['months'] as $month)
                        <tr>
                            <th class="text" scope="row">{{ \Illuminate\Support\Carbon::parse($month->month.'-01')->format('M Y') }}</th>
                            @foreach(['gross', 'business_revenue', 'burden', 'covered_salaries', 'other_salaries', 'covered_expenses', 'other_expenses', 'inventory_promotion','inventory_donation', 'burden_balance', 'profit'] as $key)
                                <td @class(['neg' => ($month->$key ?? 0) < 0])>{{ $money($month->$key ?? null) }}</td>
                            @endforeach
                            <td class="text"><span @class(['pill', 'ok' => $month->status === 'Recorded inputs complete'])>{{ $month->status === 'Recorded inputs complete' ? 'Complete' : $month->status }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                    @if($profit)
                        <tfoot><tr><th class="text" scope="row">Total</th><td>{{ $money($total['gross'] ?? null) }}</td>
                            @foreach(['business_revenue', 'burden', 'covered_salaries', 'other_salaries', 'covered_expenses', 'other_expenses', 'inventory_promotion','inventory_donation', 'burden_balance', 'profit'] as $key)<td>{{ $money($profit[$key]) }}</td>@endforeach
                            <td class="text"></td></tr></tfoot>
                    @endif
                </table></div>
            @endif
        </section>
    </div>

    <section class="panel" aria-labelledby="center-streamers-title">
        <h3 id="center-streamers-title">Streamer comparison <small>select a streamer for their record</small></h3>
        @if($overview['streamers']->isEmpty())
            <p class="empty">No streamer lines recorded in this period.</p>
        @else
            <div class="ctable"><table>
                <thead><tr><th class="text" scope="col">Streamer</th><th scope="col">Lines</th><th scope="col">Hours Streamed</th><th scope="col">Gross Rev</th><th scope="col">Product Cost</th><th scope="col">Burden Rate</th><th scope="col">Net Rev</th><th scope="col">Compensation</th><th scope="col">Bus Rev</th><th scope="col">Profit Per Hour</th><th scope="col">Net Profit Margin</th><th scope="col">Incomplete</th></tr></thead>
                <tbody>
                @foreach($overview['streamers'] as $row)
                    <tr>
                        <th class="text" scope="row">@if($row['streamer_id'])<a href="{{ route('filament.admin.pages.accounting-reports', ['report' => 'streamer', 'streamer' => $row['streamer_id']] + $scope) }}">{{ $row['streamer'] }}</a>@else{{ $row['streamer'] }}@endif</th>
                        <td>{{ $row['lines'] }}</td>
                        <td>{{ $hours($row['hours']) }}</td>
                        @foreach(['gross', 'cost', 'burden', 'basis', 'compensation', 'business', 'profit_hour'] as $key)<td @class(['neg' => ($row[$key] ?? 0) < 0])>{{ $money($row[$key]) }}</td>@endforeach
                        <td>{{ $percent($row['margin']) }}</td>
                        <td>@if($row['missing'])<span class="pill">{{ $row['missing'] }}</span>@else<span class="pill ok">0</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot><tr><th class="text" scope="row">Total</th><td>{{ $total['lines'] }}</td><td>{{ $hours($total['hours']) }}</td>
                    @foreach(['gross', 'cost', 'burden', 'basis', 'compensation', 'business', 'profit_hour'] as $key)<td>{{ $money($total[$key]) }}</td>@endforeach
                    <td>{{ $percent($total['margin']) }}</td><td>{{ $total['missing'] }}</td></tr></tfoot>
            </table></div>
        @endif
    </section>

    <section class="panel" aria-labelledby="center-channels-title">
        <h3 id="center-channels-title">Sales by channel <small>from the Sales worksheet</small></h3>
        <p class="note">Gross Rev here is completed earnings, or estimated Whatnot net before settlement, as on the Sales worksheet. Shows and hours count livestreams; fees, Gross Rev and tips include Marketplace orders.</p>
        @if($overview['channels']->isEmpty())
            <p class="empty">No sales recorded in this period.</p>
        @else
            <div class="ctable"><table>
                <thead><tr><th class="text" scope="col">Channel</th><th scope="col">Shows</th><th scope="col">Fees</th><th scope="col">Gross Rev</th><th scope="col">Tips</th><th scope="col">Hours</th><th scope="col">Sales / hr</th></tr></thead>
                <tbody>
                @foreach($overview['channels'] as $row)
                    <tr><th class="text" scope="row">{{ $row['channel'] }}</th><td>{{ $row['shows'] }}</td><td>{{ $money($row['fees']) }}</td><td>{{ $money($row['sales_revenue']) }}</td><td>{{ $money($row['tips']) }}</td><td>{{ $hours($row['hours']) }}</td><td>{{ $money($row['sales_hour']) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </section>
</section>
