
        <nav class="accounting-tabs" aria-label="Accounting reports">
            @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll'] as $tab=>$label)
                <a @if($report===$tab) aria-current="page" @endif href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>$tab,'business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']]) }}">{{ $label }}</a>
            @endforeach
            @if(auth()->user()->isAccounting())<a href="{{ route('accounting.loans') }}">Loans</a>@endif
            @if(auth()->user()->isOwner() && !auth()->user()->isAccounting())<a href="{{ route('filament.admin.pages.accounting-expenses',['business'=>$businessId,'month'=>substr($filters['from'],0,7)]) }}">Manage Expenses</a>@endif
        </nav>
        @unless($nativeAccounting)<h1>{{ $report === 'profit' ? 'Accounting Reports' : ucfirst($report).' report' }}</h1>@endunless
        @if($report === 'profit')
        <p class="report-intro">Revenue, expenses and profitability across your business.</p>
        @else
        <p>{{ $report === 'sales' ? 'Livestream sales by show date and current primary host business. Estimated and completed earnings are separate; Assigned Marketplace orders are listed separately as provisional, based on current streamer business. Conflicting or unmatched ledger earnings remain blank. Marketplace refunds are already included in corrections and net; do not subtract them again. Livestream refunds show approved ledger attributions by show date for reference only; they are not subtracted from recorded earnings.' : 'Finalized payroll lines by pay period end date and recorded run business. Tips are already included where applicable; do not add them again.' }}</p>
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
            <form class="filters" method="get" action="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>$report]) }}">
                @if($nativeAccounting)<input type="hidden" name="report" value="{{ $report }}">@endif
                @if($report === 'profit')<input type="hidden" name="view" value="{{ request('view','dashboard') }}">@endif
                <label>Business
                    <select name="business" required>
                        @foreach ($businesses as $id => $name)
                            <option value="{{ $id }}" @selected($businessId === $id)>{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>From
                    <input type="date" name="from" value="{{ $filters['from'] }}" required>
                </label>
                <label>Through
                    <input type="date" name="until" value="{{ $filters['until'] }}" required>
                </label>
                <button type="submit">Apply filters</button>
                <button class="secondary" type="submit" formaction="{{ route('accounting.reports.download', ['report'=>$report]) }}" name="format" value="csv">Download CSV</button>
                <button class="secondary" type="submit" name="format" value="xlsx" formaction="{{ route('accounting.reports.download', ['report'=>$report]) }}">Download Excel</button>
                <button class="secondary" type="submit" name="format" value="pdf" formaction="{{ route('accounting.reports.download', ['report'=>$report]) }}">Download PDF</button>
            </form>

            @if($report === 'profit')
                <nav class="report-switch" aria-label="Report presentation">
                    <a href="{{ request()->fullUrlWithQuery(['view'=>'dashboard']) }}" @if(request('view','dashboard')==='dashboard') aria-current="page" @endif>Dashboard</a>
                    <a href="{{ request()->fullUrlWithQuery(['view'=>'table']) }}" @if(request('view')==='table') aria-current="page" @endif>Spreadsheet view</a>
                    <a href="{{ request()->fullUrlWithQuery(['from'=>substr($filters['from'],0,4).'-01-01','until'=>substr($filters['from'],0,4).'-12-31']) }}">Full year</a>
                </nav>
                @if(request('view','dashboard') !== 'table')
                    @include('accounting.profit-dashboard')
                @endif
            @endif
            @if($businessProfit->isNotEmpty())
                @php
                    $workbookColumns = \App\Services\AccountingProfitReport::WORKBOOK_COLUMNS;
                    $monthlyRevenue = $rows->keyBy('month');
                @endphp
                <section class="workbook-panel"><div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-calendar-days" class="h-5 w-5" /></span><div><h2>Monthly Totals</h2><small>Revenue and streamer performance</small></div></div>
                <p class="report-note">Gross Rev is after Whatnot fees. Net Rev is after burden, before profit share. Profit Per Hour and Net Profit Margin use Net Rev, as in the workbook formulas.</p>
                <div class="table" role="region" aria-label="Monthly revenue totals" tabindex="0"><table><thead><tr><th scope="col">Month</th>@foreach($workbookColumns as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead><tbody>
                @foreach($businessProfit as $item)
                    @php($revenue = $monthlyRevenue->get(preg_match('/^\d{4}-\d{2}$/',$item->month) ? $item->month.' subtotal' : $item->month))
                    <tr @class(['subtotal'=>str_contains($item->month,'total')])><th scope="row">{{ preg_match('/^\d{4}-\d{2}$/',$item->month) ? \Illuminate\Support\Carbon::parse($item->month.'-01')->format('M Y') : str_replace('selected-period total','Total',$item->month) }}</th>
                    @foreach($workbookColumns as $key=>$label)
                        @php($value = $revenue?->$key)
                        <td class="amount">{{ $value === null ? '—' : (in_array($key,['hours','margin'],true) ? number_format($value,2).($key==='margin'?'%':'') : (' }}</td>
                    @endforeach
                    </tr>
                @endforeach
                </tbody></table></div>
                </section><section class="workbook-panel"><div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-arrow-trending-up" class="h-5 w-5" /></span><div><h2>Profit / Loss</h2><small>Monthly salaries, expenses and profitability</small></div></div>
                <p>Final profit is available once the month, payroll and expenses are complete.</p>
                <div class="table" role="region" aria-label="Monthly expense reconciliation" tabindex="0"><table><thead><tr>
                @foreach(['Month','Bus Rev','Burden Rate','Salaries Included','Other Salaries','Expenses Included','Other Expenses','Burden Rate Balance','Profit/Loss','Payroll Before Deductions','Status'] as $heading)<th scope="col">{{ $heading }}</th>@endforeach
                </tr></thead><tbody>@foreach($businessProfit as $item)<tr @class(['subtotal'=>str_contains($item->month,'total')])><th scope="row">{{ preg_match('/^\d{4}-\d{2}$/',$item->month) ? \Illuminate\Support\Carbon::parse($item->month.'-01')->format('M Y') : str_replace('selected-period total','Total',$item->month) }} @if(preg_match('/^\d{4}-\d{2}$/', $item->month)) @php($monthFrom = max($filters['from'], $item->month.'-01')) @php($monthUntil = min($filters['until'], \Illuminate\Support\Carbon::parse($item->month.'-01')->endOfMonth()->toDateString())) <div style="font-size:.8rem"><a href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>'sales','business'=>$businessId,'from'=>$monthFrom,'until'=>$monthUntil]) }}">Sales detail</a> · <a href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>'payroll','business'=>$businessId,'from'=>$monthFrom,'until'=>$monthUntil]) }}">Payroll detail</a></div> @endif</th>
                @foreach(['business_revenue','burden','covered_salaries','other_salaries','covered_expenses','other_expenses','burden_balance','profit','recorded_compensation'] as $key)<td class="amount">{{ $item->$key === null ? '—' : ('</td>@endforeach<td><span @class(['report-status','complete'=>$item->status==='Recorded inputs complete'])>{{ $item->status==='Recorded inputs complete'?'Complete':$item->status }}</span></td></tr>@endforeach</tbody></table></div></section>
            @endif
            @if($summary->isNotEmpty())
                <h2>Payroll by compensation type</h2>
                <p>Tips are included in recorded net pay where applicable, not additional payments.</p>
                <div class="table" role="region" aria-label="Payroll summary" tabindex="0">
                    <table><thead><tr><th scope="col">Type</th><th scope="col">Net pay</th><th scope="col">Pay before loan/ledger deductions</th><th scope="col">Included tips</th><th scope="col">Loan deductions</th><th scope="col">Ledger deductions</th></tr></thead>
                    <tbody>@foreach($summary as $item)
                        <tr><th scope="row">{{ str($item['type'])->headline() }}</th>@foreach(['net','compensation','tips','loan','ledger'] as $key)<td class="amount">{{ $item[$key] === null ? '—' : number_format($item[$key],2) }}</td>@endforeach</tr>
                    @endforeach
                    <tr><th scope="row">Total</th>@foreach(['net','compensation','tips','loan','ledger'] as $key)<td class="amount">{{ $summary->contains(fn ($item) => $item[$key] === null) ? '—' : number_format($summary->sum($key),2) }}</td>@endforeach</tr>
                    </tbody></table>
                </div>
            @endif
            @if ($rows->isEmpty())
                <p>No records found for the selected business.</p>
            @else
                @if($report==='profit')<h2>Streamer detail</h2>@else<p>{{ $rows->count() }} recorded lines.</p>@endif
                <div class="table" role="region" aria-label="Report results" tabindex="0">
                    <table>
                        <thead><tr>
                            @foreach ($columns as $heading)
                                <th scope="col">{{ $heading }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($report==='profit' ? $rows->filter(fn($r)=>$r->streamer!=='Total') : $rows as $row)
                                <tr @class(['subtotal' => $report === 'profit' && $row->streamer === 'Total'])>
                                    @foreach ($columns as $key => $heading)
                                        <td @class(['amount' => $loop->index >= 5])>{{ ($row->$key ?? null) === null ? '—' : (in_array($key,['gross','fees','net','settled','tips','corrections','refunds','cost','basis','hours','business','burden','sales_hour','profit_hour','margin','compensation','loan','ledger'],true) && is_numeric($row->$key) ? number_format($row->$key,2) : $row->$key) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
.number_format($value,2))) }}</td>
                    @endforeach
                    </tr>
                @endforeach
                </tbody></table></div>
                </section><section class="workbook-panel"><div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-arrow-trending-up" class="h-5 w-5" /></span><div><h2>Profit / Loss</h2><small>Monthly salaries, expenses and profitability</small></div></div>
                <p>Final profit is available once the month, payroll and expenses are complete.</p>
                <div class="table" role="region" aria-label="Monthly expense reconciliation" tabindex="0"><table><thead><tr>
                @foreach(['Month','Bus Rev','Burden Rate','Salaries Included','Other Salaries','Expenses Included','Other Expenses','Burden Rate Balance','Profit/Loss','Payroll Before Deductions','Status'] as $heading)<th scope="col">{{ $heading }}</th>@endforeach
                </tr></thead><tbody>@foreach($businessProfit as $item)<tr @class(['subtotal'=>str_contains($item->month,'total')])><th scope="row">{{ preg_match('/^\d{4}-\d{2}$/',$item->month) ? \Illuminate\Support\Carbon::parse($item->month.'-01')->format('M Y') : str_replace('selected-period total','Total',$item->month) }} @if(preg_match('/^\d{4}-\d{2}$/', $item->month)) @php($monthFrom = max($filters['from'], $item->month.'-01')) @php($monthUntil = min($filters['until'], \Illuminate\Support\Carbon::parse($item->month.'-01')->endOfMonth()->toDateString())) <div style="font-size:.8rem"><a href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>'sales','business'=>$businessId,'from'=>$monthFrom,'until'=>$monthUntil]) }}">Sales detail</a> · <a href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>'payroll','business'=>$businessId,'from'=>$monthFrom,'until'=>$monthUntil]) }}">Payroll detail</a></div> @endif</th>
                @foreach(['business_revenue','burden','covered_salaries','other_salaries','covered_expenses','other_expenses','burden_balance','profit','recorded_compensation'] as $key)<td class="amount">{{ $item->$key === null ? '—' : number_format($item->$key,2) }}</td>@endforeach<td><span @class(['report-status','complete'=>$item->status==='Recorded inputs complete'])>{{ $item->status==='Recorded inputs complete'?'Complete':$item->status }}</span></td></tr>@endforeach</tbody></table></div></section>
            @endif
            @if($summary->isNotEmpty())
                <h2>Payroll by compensation type</h2>
                <p>Tips are included in recorded net pay where applicable, not additional payments.</p>
                <div class="table" role="region" aria-label="Payroll summary" tabindex="0">
                    <table><thead><tr><th scope="col">Type</th><th scope="col">Net pay</th><th scope="col">Pay before loan/ledger deductions</th><th scope="col">Included tips</th><th scope="col">Loan deductions</th><th scope="col">Ledger deductions</th></tr></thead>
                    <tbody>@foreach($summary as $item)
                        <tr><th scope="row">{{ str($item['type'])->headline() }}</th>@foreach(['net','compensation','tips','loan','ledger'] as $key)<td class="amount">{{ $item[$key] === null ? '—' : number_format($item[$key],2) }}</td>@endforeach</tr>
                    @endforeach
                    <tr><th scope="row">Total</th>@foreach(['net','compensation','tips','loan','ledger'] as $key)<td class="amount">{{ $summary->contains(fn ($item) => $item[$key] === null) ? '—' : number_format($summary->sum($key),2) }}</td>@endforeach</tr>
                    </tbody></table>
                </div>
            @endif
            @if ($rows->isEmpty())
                <p>No records found for the selected business.</p>
            @else
                @if($report==='profit')<h2>Streamer detail</h2>@else<p>{{ $rows->count() }} recorded lines.</p>@endif
                <div class="table" role="region" aria-label="Report results" tabindex="0">
                    <table>
                        <thead><tr>
                            @foreach ($columns as $heading)
                                <th scope="col">{{ $heading }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($report==='profit' ? $rows->filter(fn($r)=>$r->streamer!=='Total') : $rows as $row)
                                <tr @class(['subtotal' => $report === 'profit' && $row->streamer === 'Total'])>
                                    @foreach ($columns as $key => $heading)
                                        <td @class(['amount' => $loop->index >= 5])>{{ ($row->$key ?? null) === null ? '—' : (in_array($key,['gross','fees','net','settled','tips','corrections','refunds','cost','basis','hours','business','burden','sales_hour','profit_hour','margin','compensation','loan','ledger'],true) && is_numeric($row->$key) ? number_format($row->$key,2) : $row->$key) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
.number_format($item->$key,2)) }}</td>@endforeach<td><span @class(['report-status','complete'=>$item->status==='Recorded inputs complete'])>{{ $item->status==='Recorded inputs complete'?'Complete':$item->status }}</span></td></tr>@endforeach</tbody></table></div></section>
            @endif
            @if($summary->isNotEmpty())
                <h2>Payroll by compensation type</h2>
                <p>Tips are included in recorded net pay where applicable, not additional payments.</p>
                <div class="table" role="region" aria-label="Payroll summary" tabindex="0">
                    <table><thead><tr><th scope="col">Type</th><th scope="col">Net pay</th><th scope="col">Pay before loan/ledger deductions</th><th scope="col">Included tips</th><th scope="col">Loan deductions</th><th scope="col">Ledger deductions</th></tr></thead>
                    <tbody>@foreach($summary as $item)
                        <tr><th scope="row">{{ str($item['type'])->headline() }}</th>@foreach(['net','compensation','tips','loan','ledger'] as $key)<td class="amount">{{ $item[$key] === null ? '—' : number_format($item[$key],2) }}</td>@endforeach</tr>
                    @endforeach
                    <tr><th scope="row">Total</th>@foreach(['net','compensation','tips','loan','ledger'] as $key)<td class="amount">{{ $summary->contains(fn ($item) => $item[$key] === null) ? '—' : number_format($summary->sum($key),2) }}</td>@endforeach</tr>
                    </tbody></table>
                </div>
            @endif
            @if ($rows->isEmpty())
                <p>No records found for the selected business.</p>
            @else
                @if($report==='profit')<h2>Streamer detail</h2>@else<p>{{ $rows->count() }} recorded lines.</p>@endif
                <div class="table" role="region" aria-label="Report results" tabindex="0">
                    <table>
                        <thead><tr>
                            @foreach ($columns as $heading)
                                <th scope="col">{{ $heading }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($report==='profit' ? $rows->filter(fn($r)=>$r->streamer!=='Total') : $rows as $row)
                                <tr @class(['subtotal' => $report === 'profit' && $row->streamer === 'Total'])>
                                    @foreach ($columns as $key => $heading)
                                        <td @class(['amount' => $loop->index >= 5])>{{ ($row->$key ?? null) === null ? '—' : (in_array($key,['gross','fees','net','settled','tips','corrections','refunds','cost','basis','hours','business','burden','sales_hour','profit_hour','margin','compensation','loan','ledger'],true) && is_numeric($row->$key) ? number_format($row->$key,2) : $row->$key) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
.number_format($value,2))) }}</td>
                    @endforeach
                    </tr>
                @endforeach
                </tbody></table></div>
                </section><section class="workbook-panel"><div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-arrow-trending-up" class="h-5 w-5" /></span><div><h2>Profit / Loss</h2><small>Monthly salaries, expenses and profitability</small></div></div>
                <p>Final profit is available once the month, payroll and expenses are complete.</p>
                <div class="table" role="region" aria-label="Monthly expense reconciliation" tabindex="0"><table><thead><tr>
                @foreach(['Month','Bus Rev','Burden Rate','Salaries Included','Other Salaries','Expenses Included','Other Expenses','Burden Rate Balance','Profit/Loss','Payroll Before Deductions','Status'] as $heading)<th scope="col">{{ $heading }}</th>@endforeach
                </tr></thead><tbody>@foreach($businessProfit as $item)<tr @class(['subtotal'=>str_contains($item->month,'total')])><th scope="row">{{ preg_match('/^\d{4}-\d{2}$/',$item->month) ? \Illuminate\Support\Carbon::parse($item->month.'-01')->format('M Y') : str_replace('selected-period total','Total',$item->month) }} @if(preg_match('/^\d{4}-\d{2}$/', $item->month)) @php($monthFrom = max($filters['from'], $item->month.'-01')) @php($monthUntil = min($filters['until'], \Illuminate\Support\Carbon::parse($item->month.'-01')->endOfMonth()->toDateString())) <div style="font-size:.8rem"><a href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>'sales','business'=>$businessId,'from'=>$monthFrom,'until'=>$monthUntil]) }}">Sales detail</a> · <a href="{{ route($nativeAccounting ? 'filament.admin.pages.accounting-reports' : 'accounting.reports', ['report'=>'payroll','business'=>$businessId,'from'=>$monthFrom,'until'=>$monthUntil]) }}">Payroll detail</a></div> @endif</th>
                @foreach(['business_revenue','burden','covered_salaries','other_salaries','covered_expenses','other_expenses','burden_balance','profit','recorded_compensation'] as $key)<td class="amount">{{ $item->$key === null ? '—' : number_format($item->$key,2) }}</td>@endforeach<td><span @class(['report-status','complete'=>$item->status==='Recorded inputs complete'])>{{ $item->status==='Recorded inputs complete'?'Complete':$item->status }}</span></td></tr>@endforeach</tbody></table></div></section>
            @endif
            @if($summary->isNotEmpty())
                <h2>Payroll by compensation type</h2>
                <p>Tips are included in recorded net pay where applicable, not additional payments.</p>
                <div class="table" role="region" aria-label="Payroll summary" tabindex="0">
                    <table><thead><tr><th scope="col">Type</th><th scope="col">Net pay</th><th scope="col">Pay before loan/ledger deductions</th><th scope="col">Included tips</th><th scope="col">Loan deductions</th><th scope="col">Ledger deductions</th></tr></thead>
                    <tbody>@foreach($summary as $item)
                        <tr><th scope="row">{{ str($item['type'])->headline() }}</th>@foreach(['net','compensation','tips','loan','ledger'] as $key)<td class="amount">{{ $item[$key] === null ? '—' : number_format($item[$key],2) }}</td>@endforeach</tr>
                    @endforeach
                    <tr><th scope="row">Total</th>@foreach(['net','compensation','tips','loan','ledger'] as $key)<td class="amount">{{ $summary->contains(fn ($item) => $item[$key] === null) ? '—' : number_format($summary->sum($key),2) }}</td>@endforeach</tr>
                    </tbody></table>
                </div>
            @endif
            @if ($rows->isEmpty())
                <p>No records found for the selected business.</p>
            @else
                @if($report==='profit')<h2>Streamer detail</h2>@else<p>{{ $rows->count() }} recorded lines.</p>@endif
                <div class="table" role="region" aria-label="Report results" tabindex="0">
                    <table>
                        <thead><tr>
                            @foreach ($columns as $heading)
                                <th scope="col">{{ $heading }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($report==='profit' ? $rows->filter(fn($r)=>$r->streamer!=='Total') : $rows as $row)
                                <tr @class(['subtotal' => $report === 'profit' && $row->streamer === 'Total'])>
                                    @foreach ($columns as $key => $heading)
                                        <td @class(['amount' => $loop->index >= 5])>{{ ($row->$key ?? null) === null ? '—' : (in_array($key,['gross','fees','net','settled','tips','corrections','refunds','cost','basis','hours','business','burden','sales_hour','profit_hour','margin','compensation','loan','ledger'],true) && is_numeric($row->$key) ? number_format($row->$key,2) : $row->$key) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
