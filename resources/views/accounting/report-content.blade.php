
        @if($nativeAccounting && $report === 'profit' && !empty($expenseEditor) && auth()->user()->isOwner() && !auth()->user()->isAccounting())
            <a class="expense-edit-link" href="{{ route('filament.admin.pages.accounting-reports',['report'=>'profit','business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until'],'view'=>request('view','table'),'compare'=>$filters['compare']??'none']) }}">← Back to Accounting Reports</a>
            @include('accounting.expense-editor')
        @else
        <nav class="accounting-tabs" aria-label="Accounting reports">
            @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll'] as $tab=>$label)
                <a @if($report===$tab) aria-current="page" @endif href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>$tab,'business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']]) }}">{{ $label }}</a>
            @endforeach
            <a href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.loans', ['report'=>'loans','business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']]) }}">Loans</a>
        </nav>
        @include('accounting.report-heading', ['headingLevel' => $nativeAccounting ? 'h2' : 'h1'])
        @if($report !== 'profit')
            <details class="accounting-report-notes">
                <summary>How these figures are counted</summary>
            <p>{{ $report === 'sales' ? 'Livestream sales by show date and current primary host business. Estimated and completed earnings are separate; Assigned Marketplace orders are listed separately as provisional, based on current streamer business. Conflicting or unmatched ledger earnings remain blank. Marketplace refunds are already included in corrections and net; do not subtract them again. Livestream refunds show approved ledger attributions by show date for reference only; they are not subtracted from recorded earnings.' : 'Finalized payroll lines by pay period end date and recorded run business. Tips are already included where applicable; do not add them again.' }}</p>
            </details>
        @endif

        @if ($errors->any())
            <ul class="errors" role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        @if ($businesses->isEmpty())
            <p>No businesses are assigned to your Accounting account. Contact the owner for access.</p>
        @else
            @unless($nativeAccounting)
            <div class="business-switch" role="group" aria-label="Quick business selection">
                @foreach($businesses as $id=>$name)
                    @if(in_array(preg_replace('/[^a-z]/','',strtolower($name)),['vcx','vortexcollects','estilldistribution'],true))
                        <a @if($businessId===(int)$id) aria-current="true" @endif href="{{ request()->fullUrlWithQuery(['business'=>$id,'from'=>$filters['from'],'until'=>$filters['until']]) }}">{{ $name }}</a>
                    @endif
                @endforeach
            </div>
            @endunless
            <form class="filters" method="get" action="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>$report]) }}">
                @if($nativeAccounting)<input type="hidden" name="report" value="{{ $report }}">@endif
                @if($report === 'profit')<input type="hidden" name="view" value="{{ request('view','table') }}">@endif
                <label>Business
                    <select name="business" required>
                        @foreach ($businesses as $id => $name)
                            <option value="{{ $id }}" @selected($businessId === (int) $id)>{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>From
                    <input type="date" name="from" value="{{ $filters['from'] }}" required>
                </label>
                <label>Through
                    <input type="date" name="until" value="{{ $filters['until'] }}" required>
                </label>
                @if($report==='profit')
                    <label>Compare to<select name="compare"><option value="none" @selected(($filters['compare']??'none')==='none')>No comparison</option><option value="previous" @selected(($filters['compare']??'none')==='previous')>Previous period</option></select></label>
                @endif
                <button type="submit">Apply filters</button>
                <div class="accounting-export-actions" role="group" aria-label="Export report"><span class="export-label">Export report</span>
                    @foreach(['csv'=>'CSV','xlsx'=>'Excel','pdf'=>'PDF'] as $format=>$label)
                        <button class="secondary" type="submit" formaction="{{ route('accounting.reports.download',['report'=>$report]) }}" name="format" value="{{ $format }}">{{ $label }}</button>
                    @endforeach
                </div>
            </form>
            @if($report==='profit')
                <div class="accounting-quick-tools">
                <div class="quick-filters" aria-label="Quick date ranges">
                    @php
                        $today = now('America/Chicago');
                    @endphp
                    @foreach(['This month'=>[$today->copy()->startOfMonth()->toDateString(),$today->toDateString()],'Last month'=>[$today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),$today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],'This year'=>[$today->copy()->startOfYear()->toDateString(),$today->toDateString()]] as $label=>$range)
                        <a href="{{ request()->fullUrlWithQuery(['business'=>$businessId,'from'=>$range[0],'until'=>$range[1]]) }}">{{ $label }}</a>
                    @endforeach
                    @if($comparison)<span>Compared with {{ $comparison['from'] }} – {{ $comparison['until'] }}</span>@endif
                </div>
            @endif

            @if($nativeAccounting && $report === 'profit' && auth()->user()->isOwner() && !auth()->user()->isAccounting())
                <form class="filters expense-month-picker" method="get" action="{{ route('filament.admin.pages.accounting-reports') }}#expense-editor">
                    <input type="hidden" name="report" value="profit">
                    <input type="hidden" name="business" value="{{ $businessId }}">
                    <input type="hidden" name="from" value="{{ $filters['from'] }}">
                    <input type="hidden" name="until" value="{{ $filters['until'] }}">
                    <input type="hidden" name="view" value="{{ request('view','table') }}">
                    <input type="hidden" name="compare" value="{{ $filters['compare'] ?? 'none' }}">
                    <label>Expense month
                        <input type="month" name="expense_month" value="{{ $expenseEditor['month'] ?? substr($filters['until'],0,7) }}" required>
                    </label>
                    <button type="submit">Monthly expenses</button>
                </form>
            @endif
            @if($report==='profit')</div>@endif


            @if($report === 'profit')
                <nav class="report-switch" aria-label="Report presentation">
                    <a href="{{ request()->fullUrlWithQuery(['view'=>'dashboard']) }}" @if(request('view','table')==='dashboard') aria-current="page" @endif>Overview</a>
                    <a href="{{ request()->fullUrlWithQuery(['view'=>'table']) }}" @if(request('view','table')==='table') aria-current="page" @endif>Spreadsheet view</a>
                    <a href="{{ request()->fullUrlWithQuery(['from'=>substr($filters['from'],0,4).'-01-01','until'=>substr($filters['from'],0,4).'-12-31']) }}">Full year</a>
                </nav>
                @if(request('view','table') !== 'table')
                    @include('accounting.profit-dashboard')
                @endif
            @endif
            @if(in_array($report,['sales','payroll'],true))
                @include('accounting.activity-overview')
            @endif
            @if($businessProfit->isNotEmpty())
                <div class="accounting-workbook-summary">
                <section class="workbook-panel workbook-revenue"><div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-calendar-days" class="h-5 w-5" /></span><div><h2>Monthly Totals</h2><small>Revenue and streamer performance</small></div></div>
                <p class="report-note">Gross Rev is after Whatnot fees. Net Rev is after burden, before profit share. Profit Per Hour and Net Profit Margin use Net Rev, as in the workbook formulas.</p>
                <div class="workbook-split">

                <div class="table workbook-table" role="region" aria-label="Monthly revenue totals" tabindex="0"><table><thead><tr><th scope="col">Month</th>@foreach(\App\Services\AccountingProfitReport::WORKBOOK_COLUMNS as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead><tbody>
                @foreach($businessProfit as $item)
                    @php
                        $revenue = $rows->firstWhere('month',preg_match('/^\d{4}-\d{2}$/',$item->month) ? $item->month.' subtotal' : $item->month);
                    @endphp
                    <tr @class(['subtotal'=>str_contains($item->month,'total')])><th scope="row">{{ preg_match('/^\d{4}-\d{2}$/',$item->month) ? \Illuminate\Support\Carbon::parse($item->month.'-01')->format('M Y') : str_replace('selected-period total','Total',$item->month) }}</th>
                    @foreach(\App\Services\AccountingProfitReport::WORKBOOK_COLUMNS as $key=>$label)
                        @php
                            $value = $revenue?->$key;
                        @endphp
                        <td class="amount">{{ $value === null ? '—' : (in_array($key,['hours','margin'],true) ? number_format($value,2).($key==='margin'?'%':'') : \App\Support\AccountingDisplay::money($value)) }}</td>
                    @endforeach
                    </tr>
                @endforeach
                </tbody></table></div></div>
                </section><section id="monthly-profit-loss" class="workbook-panel workbook-profit"><div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-arrow-trending-up" class="h-5 w-5" /></span><div><h2>Profit / Loss</h2><small>Monthly salaries, expenses and profitability</small></div></div>
                <p>Final profit is available once the month, payroll and expenses are complete. @if($nativeAccounting && auth()->user()->isOwner() && !auth()->user()->isAccounting())<a class="expense-edit-link" href="{{ request()->fullUrlWithQuery(['business'=>$businessId,'expense_month'=>substr($filters['until'],0,7)]) }}#expense-editor">+ Add / edit expenses</a>@endif</p>
                <div class="workbook-split">

                <div class="table workbook-table" role="region" aria-label="Monthly expense reconciliation" tabindex="0"><table><thead><tr>
                @foreach(['Month','Bus Rev','Burden Rate','Salaries Included','Other Salaries','Expenses Included','Other Expenses','Burden Rate Balance','Profit/Loss','Payroll Before Deductions','Status'] as $heading)<th scope="col" @class(['text-heading'=>in_array($heading,['Month','Status'],true)])>{{ $heading }}</th>@endforeach
                </tr></thead><tbody>@foreach($businessProfit as $item)<tr @class(['subtotal'=>str_contains($item->month,'total')])><th scope="row">{{ preg_match('/^\d{4}-\d{2}$/',$item->month) ? \Illuminate\Support\Carbon::parse($item->month.'-01')->format('M Y') : str_replace('selected-period total','Total',$item->month) }} @if(preg_match('/^\d{4}-\d{2}$/', $item->month)) @php
                    $monthFrom = max($filters['from'], $item->month.'-01');
                    $monthUntil = min($filters['until'], \Illuminate\Support\Carbon::parse($item->month.'-01')->endOfMonth()->toDateString());
                @endphp <div class="month-detail-links"><a href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>'sales','business'=>$businessId,'from'=>$monthFrom,'until'=>$monthUntil]) }}">Sales detail</a> · <a href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>'payroll','business'=>$businessId,'from'=>$monthFrom,'until'=>$monthUntil]) }}">Payroll detail</a> @if($nativeAccounting && auth()->user()->isOwner() && !auth()->user()->isAccounting())<a class="expense-edit-link" href="{{ request()->fullUrlWithQuery(['business'=>$businessId,'expense_month'=>$item->month]) }}#expense-editor">Edit expenses</a>@endif</div> @endif</th>
                @foreach(['business_revenue','burden','covered_salaries','other_salaries','covered_expenses','other_expenses','burden_balance','profit','recorded_compensation'] as $key)<td class="amount">{{ $item->$key === null ? '—' : \App\Support\AccountingDisplay::money($item->$key) }}</td>@endforeach<td><span @class(['report-status','complete'=>$item->status==='Recorded inputs complete'])>{{ $item->status==='Recorded inputs complete'?'Complete':$item->status }}</span></td></tr>@endforeach</tbody></table></div></div></section>
                </div>
            @endif
            @if($summary->isNotEmpty())
                <h2>Payroll by compensation type</h2>
                <p>Tips are included in recorded net pay where applicable, not additional payments.</p>
                <div class="table" role="region" aria-label="Payroll summary" tabindex="0">
                    <table><thead><tr><th scope="col">Type</th><th scope="col">Net pay</th><th scope="col">Pay before loan/ledger deductions</th><th scope="col">Included tips</th><th scope="col">Loan deductions</th><th scope="col">Ledger deductions</th></tr></thead>
                    <tbody>@foreach($summary as $item)
                        <tr><th scope="row">{{ str($item['type'])->headline() }}</th>@foreach(['net','compensation','tips','loan','ledger'] as $key)<td class="amount">{{ $item[$key] === null ? '—' : \App\Support\AccountingDisplay::money($item[$key]) }}</td>@endforeach</tr>
                    @endforeach
                    <tr><th scope="row">Total</th>@foreach(['net','compensation','tips','loan','ledger'] as $key)<td class="amount">{{ $summary->contains(fn ($item) => $item[$key] === null) ? '—' : \App\Support\AccountingDisplay::money($summary->sum($key)) }}</td>@endforeach</tr>
                    </tbody></table>
                </div>
            @endif
            @if($report === 'profit' && $rows->isNotEmpty())
                @include('accounting.workbook-month-detail')
            @elseif ($rows->isEmpty())
                <p>No records found for the selected business.</p>
            @else
                <section class="workbook-panel accounting-results-panel"><div class="accounting-detail-heading"><h2>{{ $report==='profit'?'Streamer detail':($report==='sales'?'Sales results':'Payroll detail') }}</h2><span>{{ number_format($report==='profit'?$rows->where('streamer','!=','Total')->count():$rows->count()) }} records</span></div>
                <div class="table accounting-results-table" role="region" aria-label="Report results" tabindex="0">
                    <table>
                        <thead><tr>
                            @foreach ($columns as $key => $heading)
                                <th scope="col" @class(['text-heading'=>!in_array($key,['gross','fees','net','settled','tips','corrections','refunds','cost','basis','hours','business','burden','sales_hour','profit_hour','margin','compensation','loan','ledger','lines','missing'],true)])>{{ $heading }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($report==='profit' ? $rows->filter(fn($r)=>$r->streamer!=='Total') : $rows as $row)
                                <tr @class(['subtotal' => $report === 'profit' && $row->streamer === 'Total'])>
                                    @foreach ($columns as $key => $heading)
                                        <td @class(['amount' => in_array($key,['gross','fees','net','settled','tips','corrections','refunds','cost','basis','hours','business','burden','sales_hour','profit_hour','margin','compensation','loan','ledger','lines','missing'],true)])>@if($key==='status')<span class="accounting-status-pill">{{ $row->$key ?? 'Unknown' }}</span>@else{{ ($row->$key ?? null) === null ? '—' : (in_array($key,['gross','fees','net','settled','tips','corrections','refunds','cost','basis','hours','business','burden','sales_hour','profit_hour','margin','compensation','loan','ledger'],true) && is_numeric($row->$key) ? ($key==='hours' ? number_format($row->$key,2) : ($key==='margin' ? number_format($row->$key,2).'%' : \App\Support\AccountingDisplay::money($row->$key))) : $row->$key) }}@endif</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div></section>
            @endif
        @endif

        @endif
