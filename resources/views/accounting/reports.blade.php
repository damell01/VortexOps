<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ ucfirst($report) }} report · VortexOps</title>
    <style>
        :root { font: 1rem/1.5 system-ui, sans-serif; color: #211932; background: #f8f7fb; }
        body { margin: 0; }
        header { background: #25153f; color: white; }
        header, main { padding: 1rem clamp(1rem, 4vw, 3rem); }
        header, .filters { display: flex; align-items: end; flex-wrap: wrap; gap: 1rem; }
        header { justify-content: space-between; align-items: center; }
        h1 { margin-bottom: .25rem; }
        label { display: grid; gap: .25rem; }
        input, select, button { font: inherit; padding: .45rem .65rem; border-radius: .4rem; border: 1px solid #706580; }
        button { background: #5924a8; color: white; cursor: pointer; }
        button.secondary { background: white; color: #452178; }
        .table { overflow: auto; background: white; border: 1px solid #dcd6e6; border-radius: .5rem; }
        table { border-collapse: collapse; width: 100%; }
        th, td { padding: .65rem .75rem; border-bottom: 1px solid #e9e4f0; text-align: left; }
        thead { background: #eee8f8; } th { white-space: normal; } tbody tr:hover { background:#faf8ff; } .subtotal { background:#eee8f8;font-weight:600; } .report-switch a[aria-current=page] { background:#5924a8;color:white;border-radius:.5rem;padding:.4rem .8rem;text-decoration:none; } .report-switch {align-items:center;flex-wrap:wrap;}
        .amount { text-align: right; font-variant-numeric: tabular-nums; }
        .errors { color: #8b1930; }
        .dashboard { margin: 1.5rem 0; }
        .kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:1rem; }
        .kpi,.chart-panel { background:white;border:1px solid #dcd6e6;border-radius:.75rem;padding:1rem; }
        .kpi strong { display:block;font-size:1.6rem; font-variant-numeric:tabular-nums; }
        .chart-panel { margin-top:1rem; }
        .chart-row { display:grid;grid-template-columns:5rem minmax(0,1fr) 8rem;gap:.5rem;align-items:center;margin:.5rem 0; }
        .track { display:flex;background:#f0edf5;height:1rem;position:relative;border-radius:.25rem;overflow:hidden; }
        .track span { display:block;height:100%; }
        .chart-value { text-align:right;font-variant-numeric:tabular-nums; }
        .report-switch { display:flex;gap:1rem;margin:1rem 0; }
        .report-switch a { color:#452178; }
        @media print { header,nav,.filters,.report-switch {display:none!important} .chart-panel,.kpi {break-inside:avoid} }
    </style>
</head>
<body>
    <header>
        <strong>VortexOps Accounting</strong>
        <form method="post" action="{{ route('filament.admin.auth.logout') }}">
            @csrf
            <button class="secondary" type="submit">Sign out</button>
        </form>
    </header>
    <main>
        <nav aria-label="Accounting reports" style="display:flex;gap:1rem;flex-wrap:wrap;margin-bottom:1rem"><a href="{{ route('accounting.reports', ['report'=>'sales']) }}">Sales</a><a href="{{ route('accounting.reports', ['report'=>'payroll']) }}">Payroll</a>@if(auth()->user()->isAccounting())<a href="{{ route('accounting.loans') }}">Loans</a>@endif @if(auth()->user()->isOwner() && !auth()->user()->isAccounting())<a href="{{ route('accounting.expenses.manage') }}">Manage expenses</a><a href="{{ url('/admin') }}">Admin dashboard</a>@endif<a href="{{ route('accounting.reports', ['report'=>'profit']) }}">Totals / Profit</a></nav>
        <h1>{{ $report === 'profit' ? 'Totals / Profit' : ucfirst($report) }} report</h1>
        @if($report === 'profit')
        <p>Workbook-style monthly totals by show date, including recorded direct compensation and eligible marketplace activity. Salaries and operating expenses are reconciled below. Missing inputs or pending payroll prevent a completed profit figure.</p>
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
            <form class="filters" method="get" action="{{ route('accounting.reports', ['report'=>$report]) }}">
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
                    <a href="{{ request()->fullUrlWithQuery(['view'=>'dashboard']) }}" @if(request('view','dashboard')==='dashboard') aria-current="page" @endif>Visual dashboard</a>
                    <a href="{{ request()->fullUrlWithQuery(['view'=>'table']) }}" @if(request('view')==='table') aria-current="page" @endif>Spreadsheet view</a>
                    <a href="{{ request()->fullUrlWithQuery(['from'=>substr($filters['from'],0,4).'-01-01','until'=>substr($filters['from'],0,4).'-12-31']) }}">Full year</a>
                </nav>
                @if(request('view','dashboard') !== 'table')
                    @include('accounting.profit-dashboard')
                @endif
            @endif
            @if($businessProfit->isNotEmpty())
                <h2>Monthly burden and operating expense reconciliation</h2>
                <p>Partial months, pending payroll and missing inputs do not produce a completed profit figure.</p>
                <div class="table" role="region" aria-label="Monthly expense reconciliation" tabindex="0"><table><thead><tr>
                @foreach(['Month','Business revenue','Burden','Covered salaries','Covered expenses','Other salaries','Other expenses','Burden balance','Profit','Recorded payroll before deductions','Status'] as $heading)<th scope="col">{{ $heading }}</th>@endforeach
                </tr></thead><tbody>@foreach($businessProfit as $item)<tr><th scope="row">{{ $item->month }} @if(preg_match('/^\d{4}-\d{2}$/', $item->month)) @php($monthFrom = max($filters['from'], $item->month.'-01')) @php($monthUntil = min($filters['until'], \Illuminate\Support\Carbon::parse($item->month.'-01')->endOfMonth()->toDateString())) <div style="font-size:.8rem"><a href="{{ route('accounting.reports', ['report'=>'sales','business'=>$businessId,'from'=>$monthFrom,'until'=>$monthUntil]) }}">Sales detail</a> · <a href="{{ route('accounting.reports', ['report'=>'payroll','business'=>$businessId,'from'=>$monthFrom,'until'=>$monthUntil]) }}">Payroll detail</a></div> @endif</th>
                @foreach(['business_revenue','burden','covered_salaries','covered_expenses','other_salaries','other_expenses','burden_balance','profit','recorded_compensation'] as $key)<td class="amount">{{ $item->$key === null ? '—' : number_format($item->$key,2) }}</td>@endforeach<td>{{ $item->status }}</td></tr>@endforeach</tbody></table></div>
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
                <p>{{ $rows->count() }} recorded lines.</p>
                <div class="table" role="region" aria-label="Report results" tabindex="0">
                    <table>
                        <thead><tr>
                            @foreach ($columns as $heading)
                                <th scope="col">{{ $heading }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr @class(['subtotal' => $report === 'profit' && $row->streamer === 'Total'])>
                                    @foreach ($columns as $key => $heading)
                                        <td @class(['amount' => $loop->index >= 5])>{{ $row->$key === null ? '—' : (in_array($key,['gross','fees','net','settled','tips','corrections','refunds','cost','basis','hours','business','burden','sales_hour','profit_hour','margin','compensation','loan','ledger'],true) && is_numeric($row->$key) ? number_format($row->$key,2) : $row->$key) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </main>
</body>
</html>
