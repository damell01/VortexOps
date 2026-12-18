@php
    $money = fn ($value) => \App\Support\AccountingDisplay::money($value);
    $percent = fn ($value) => $value === null ? '—' : number_format((float) $value, 2).'%';
    $hours = fn ($value) => $value === null ? '—' : number_format((float) $value, 2);
    $date = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('M j, Y') : '—';
    $scope = ['business' => $businessId, 'from' => $filters['from'], 'until' => $filters['until']];
    $recordUrl = fn ($id, $extra = []) => route('filament.admin.pages.accounting-reports', ['report' => 'streamer', 'streamer' => $id] + $scope + $extra);
@endphp
<section class="vx-center" aria-labelledby="center-streamer-title">
@if(!$record)
    <div class="center-head"><div>
        <h2 id="center-streamer-title">Streamer records</h2>
        <p>Every streamer and worker of {{ $businesses[$businessId] ?? 'this business' }}. Figures are for the selected period; select a name to open their record.</p>
    </div></div>
    @include('accounting.center.filters')
    @php
        $listed = $people->keyBy('id');
        $extra = $figures->filter(fn ($row) => $row['streamer_id'] && !$listed->has($row['streamer_id']));
    @endphp
    <div class="ctable"><table>
        <thead><tr><th class="text" scope="col">Name</th><th class="text" scope="col">Type</th><th scope="col">Lines</th><th scope="col">Hours Streamed</th><th scope="col">Gross Rev</th><th scope="col">Compensation</th><th scope="col">Bus Rev</th><th scope="col">Incomplete</th></tr></thead>
        <tbody>
        @foreach($people as $person)
            @php
                $row = $figures->get($person->id);
            @endphp
            <tr>
                <th class="text" scope="row"><a href="{{ $recordUrl($person->id) }}">{{ $person->name }}</a></th>
                <td class="text">{{ $person->member_type === 'fulfillment' ? 'Fulfillment' : 'Streamer' }}{{ $person->status && $person->status !== 'active' ? ' · '.str($person->status)->headline() : '' }}</td>
                <td>{{ $row['lines'] ?? 0 }}</td><td>{{ $hours($row['hours'] ?? null) }}</td><td>{{ $money($row['gross'] ?? null) }}</td><td>{{ $money($row['compensation'] ?? null) }}</td><td>{{ $money($row['business'] ?? null) }}</td>
                <td>{{ $row ? $row['missing'] : '' }}</td>
            </tr>
        @endforeach
        @foreach($extra as $row)
            <tr><th class="text" scope="row"><a href="{{ $recordUrl($row['streamer_id']) }}">{{ $row['streamer'] }}</a></th><td class="text">Other business</td><td>{{ $row['lines'] }}</td><td>{{ $hours($row['hours']) }}</td><td>{{ $money($row['gross']) }}</td><td>{{ $money($row['compensation']) }}</td><td>{{ $money($row['business']) }}</td><td>{{ $row['missing'] }}</td></tr>
        @endforeach
        </tbody>
    </table></div>
@else
    @php
        $total = $record['total'];
        $paid = $record['paymentTotals'];
        $canLink = !auth()->user()->isAccounting();
    @endphp
    <div class="center-head">
        <div>
            <h2 id="center-streamer-title">{{ $streamer->name }}</h2>
            <p>{{ $streamer->member_type === 'fulfillment' ? 'Fulfillment worker' : 'Streamer' }} · {{ $businesses[$businessId] ?? '' }} · {{ $date($filters['from']) }} – {{ $date($filters['until']) }}</p>
        </div>
        <div class="center-filters" style="border:0;padding:0;background:transparent">
            <a href="{{ route('accounting.streamers.download', ['streamer' => $streamer->id] + $scope) }}">Shows · CSV</a>
            <a href="{{ route('filament.admin.pages.accounting-reports', ['report' => 'streamer'] + $scope) }}">All streamers</a>
        </div>
    </div>
    @include('accounting.center.filters')

    <div class="stat-strip" aria-label="Streamer totals">
        <div><span>Lines</span><strong>{{ $total['lines'] ?? 0 }}</strong></div>
        <div><span>Hours Streamed</span><strong>{{ $hours($total['hours'] ?? null) }}</strong></div>
        <div><span>Gross Rev</span><strong>{{ $money($total['gross'] ?? null) }}</strong></div>
        <div><span>Product Cost</span><strong>{{ $money($total['cost'] ?? null) }}</strong></div>
        <div><span>Burden Rate</span><strong>{{ $money($total['burden'] ?? null) }}</strong></div>
        <div><span>Net Rev</span><strong>{{ $money($total['basis'] ?? null) }}</strong></div>
        <div><span>Compensation</span><strong>{{ $money($total['compensation'] ?? null) }}</strong></div>
        <div class="is-profit"><span>Bus Rev</span><strong>{{ $money($total['business'] ?? null) }}</strong></div>
        <div><span>Paid (net)</span><strong>{{ $money($paid['net']) }}</strong></div>
    </div>

    @if($selected)
        @include('accounting.center.breakdown', ['line' => $selected])
    @endif

    <section class="panel" aria-labelledby="streamer-shows-title">
        <h3 id="streamer-shows-title">Shows <small>select a show to see how its figures were calculated</small></h3>
        @if($record['lines']->isEmpty())
            <p class="empty">No show or marketplace lines for this streamer in this business and period.</p>
        @else
            <div class="ctable"><table>
                <thead><tr><th class="text" scope="col">Date</th><th class="text" scope="col">Channel</th><th class="text" scope="col">Show</th><th scope="col">Hours</th><th scope="col">Shipments</th><th scope="col">Gross Rev</th><th scope="col">Product Cost</th><th scope="col">Burden Rate</th><th scope="col">Net Rev</th><th scope="col">Compensation</th><th scope="col">Bus Rev</th><th class="text" scope="col">Status</th></tr></thead>
                <tbody>
                @foreach($record['lines'] as $line)
                    @php
                        $key = $line->source === 'show' ? ['show' => $line->show_id] : ['order' => $line->order_id];
                        $current = $selected === $line;
                    @endphp
                    <tr @if($current) aria-current="true" @endif>
                        <td class="text">{{ $date($line->show_date) }}</td>
                        <td class="text">{{ $line->channel ?? ($line->source === 'show' ? '—' : 'Marketplace') }}</td>
                        <td class="text wrap"><a href="{{ $recordUrl($streamer->id, $key) }}#show-breakdown">{{ $line->title ?: 'Untitled' }}</a>@if($line->source === 'house') <span class="pill">House sale</span>@endif</td>
                        <td>{{ $hours($line->hours_worked) }}</td>
                        <td>{{ $line->snapshot?->shipments ?? '—' }}</td>
                        @foreach(['gross_show_revenue', 'product_cost', 'burden_amount', 'net_revenue_basis', 'compensation', 'business'] as $field)
                            <td @class(['neg' => ($line->$field ?? 0) < 0])>{{ $money($line->$field) }}</td>
                        @endforeach
                        <td class="text">@if($line->incomplete)<span class="pill" title="{{ implode('; ', $line->incomplete) }}">Incomplete</span>@else<span class="pill ok">Complete</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
                @if($total)
                    <tfoot><tr><th class="text" scope="row" colspan="3">Total ({{ $total['lines'] }} lines)</th><td>{{ $hours($total['hours']) }}</td><td></td>
                        @foreach(['gross', 'cost', 'burden', 'basis', 'compensation', 'business'] as $key)<td>{{ $money($total[$key]) }}</td>@endforeach
                        <td class="text">{{ $total['missing'] ? $total['missing'].' incomplete' : '' }}</td></tr></tfoot>
                @endif
            </table></div>
        @endif
    </section>

    <section class="panel" aria-labelledby="streamer-months-title">
        <h3 id="streamer-months-title">Monthly totals <small>the streamer's rows on the Totals / Profit worksheet</small></h3>
        @if($record['months']->isEmpty())
            <p class="empty">No monthly totals in this period.</p>
        @else
            <div class="ctable"><table>
                <thead><tr><th class="text" scope="col">Month</th><th scope="col">Lines</th><th scope="col">Hours Streamed</th><th scope="col">Gross Rev</th><th scope="col">Product Cost</th><th scope="col">Burden Rate</th><th scope="col">Net Rev</th><th scope="col">Compensation</th><th scope="col">Bus Rev</th><th scope="col">Hourly GMV</th><th scope="col">Profit Per Hour</th><th scope="col">Net Profit Margin</th></tr></thead>
                <tbody>
                @foreach($record['months'] as $month)
                    <tr><th class="text" scope="row">{{ \Illuminate\Support\Carbon::parse($month['month'].'-01')->format('M Y') }}</th><td>{{ $month['lines'] }}</td><td>{{ $hours($month['hours']) }}</td>
                        @foreach(['gross', 'cost', 'burden', 'basis', 'compensation', 'business', 'sales_hour', 'profit_hour'] as $key)<td @class(['neg' => ($month[$key] ?? 0) < 0])>{{ $money($month[$key]) }}</td>@endforeach
                        <td>{{ $percent($month['margin']) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </section>

    <section class="panel" aria-labelledby="streamer-payments-title">
        <h3 id="streamer-payments-title">Payments <small>finalized pay runs, by pay period end</small></h3>
        @if($record['payments']->isEmpty())
            <p class="empty">No finalized payments in this period.</p>
        @else
            <div class="ctable"><table>
                <thead><tr><th class="text" scope="col">Pay period</th><th class="text" scope="col">Type</th><th class="text" scope="col">Show / work</th><th scope="col">Sales pay</th><th scope="col">Tips</th><th scope="col">Profit share</th><th scope="col">Other pay</th><th scope="col">Loan deductions</th><th scope="col">Ledger deductions</th><th scope="col">Net paid</th></tr></thead>
                <tbody>
                @foreach($record['payments'] as $payment)
                    <tr>
                        <td class="text">@if($canLink)<a href="{{ \App\Filament\Resources\WeeklyPayoutBatchResource::getUrl('view', ['record' => $payment->run]) }}">{{ $date($payment->from) }} – {{ $date($payment->until) }}</a>@else{{ $date($payment->from) }} – {{ $date($payment->until) }}@endif</td>
                        <td class="text">{{ str($payment->type)->headline() }}</td>
                        <td class="text wrap">{{ $payment->work_title ?? '—' }}</td>
                        @foreach(['sales_pay', 'tips_pay', 'profit_share_pay', 'other_pay', 'loan', 'ledger', 'net'] as $key)<td>{{ $money($payment->$key) }}</td>@endforeach
                    </tr>
                @endforeach
                </tbody>
                <tfoot><tr><th class="text" scope="row" colspan="3">Total</th>@foreach(['sales_pay', 'tips_pay', 'profit_share_pay', 'other_pay', 'loan', 'ledger', 'net'] as $key)<td>{{ $money($paid[$key]) }}</td>@endforeach</tr></tfoot>
            </table></div>
        @endif
    </section>

    <div class="center-sections">
        <section class="panel" aria-labelledby="streamer-loans-title">
            <h3 id="streamer-loans-title">Loans <small>balances are current</small></h3>
            @if($record['loans']->isEmpty())
                <p class="empty">No loans.</p>
            @else
                <div class="ctable"><table>
                    <thead><tr><th class="text" scope="col">Loan</th><th class="text" scope="col">Status</th><th scope="col">Original</th><th scope="col">Paid this period</th><th scope="col">Balance</th></tr></thead>
                    <tbody>
                    @foreach($record['loans'] as $loan)
                        <tr><td class="text">@if($canLink)<a href="{{ \App\Filament\Resources\StreamerLoanResource::getUrl('view', ['record' => $loan['loan_id']]) }}">#{{ $loan['loan_id'] }}</a>@else#{{ $loan['loan_id'] }}@endif {{ $loan['label'] }}</td><td class="text">{{ str($loan['current_status'])->headline() }}</td><td>{{ $money($loan['original_amount']) }}</td><td>{{ $money($loan['period_total_payments']) }}</td><td>{{ $money($loan['current_balance']) }}</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </section>
        <section class="panel" aria-labelledby="streamer-charges-title">
            <h3 id="streamer-charges-title">Refunds and shipping <small>approved ledger entries for review, not deducted again</small></h3>
            @if($record['charges']->isEmpty())
                <p class="empty">No refund or shipping entries attributed in this period.</p>
            @else
                <div class="ctable"><table>
                    <thead><tr><th class="text" scope="col">Date</th><th class="text" scope="col">Order</th><th class="text" scope="col">Category</th><th scope="col">Signed amount</th></tr></thead>
                    <tbody>
                    @foreach($record['charges'] as $charge)
                        <tr><td class="text">{{ $date($charge['date']) }}</td><td class="text">{{ $charge['order_id'] ?? '—' }}</td><td class="text">{{ str($charge['category'])->headline() }}</td><td @class(['neg' => $charge['amount'] < 0])>{{ $money($charge['amount']) }}</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </section>
    </div>
@endif
</section>
