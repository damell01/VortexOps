@php
    $pageRoute = $nativeAccounting ? 'filament.admin.pages.accounting-reports' : ($report === 'loans' ? 'accounting.loans' : 'accounting.reports');
    $downloadRoute = $report === 'loans' ? 'accounting.loans.download' : 'accounting.reports.download';
    $params = ['report'=>$report,'business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until'],'compare'=>$filters['compare'] ?? 'none'];
@endphp
<header id="accounting-report-top" class="accounting-mockup-header">
    <h2>Accounting reports</h2>
    @if($businesses->isNotEmpty())
        <form class="accounting-mockup-controls" method="get" action="{{ route($pageRoute, $pageRoute === 'accounting.reports' ? ['report'=>$report] : []) }}#accounting-report-top">
            <input type="hidden" name="report" value="{{ $report }}">
            @if($report === 'profit')
                <input type="hidden" name="view" value="{{ request('view','table') }}">
            @endif
            <select name="business" aria-label="Business" required>
                @foreach($businesses as $id=>$name)
                    <option value="{{ $id }}" @selected((int)$id === $businessId)>{{ $name }}</option>
                @endforeach
            </select>
            <details class="accounting-mockup-menu">
                <summary><x-filament::icon icon="heroicon-o-calendar-days" /> {{ \Illuminate\Support\Carbon::parse($filters['from'])->format('M j') }} – {{ \Illuminate\Support\Carbon::parse($filters['until'])->format('M j, Y') }}</summary>
                <div class="accounting-mockup-popover">
                    <label>From<input type="date" name="from" value="{{ $filters['from'] }}" required></label>
                    <label>Through<input type="date" name="until" value="{{ $filters['until'] }}" required></label>
                    @if($report === 'profit')
                        <label>Compare to<select name="compare"><option value="none">No comparison</option><option value="previous" @selected(($filters['compare']??'none')==='previous')>Previous period</option></select></label>
                    @endif
                </div>
            </details>
            <button type="submit">Apply filters</button>
            <a class="accounting-mockup-primary" href="{{ route($downloadRoute,$params+['format'=>'csv']) }}"><x-filament::icon icon="heroicon-o-arrow-down-tray" /> Download CSV</a>
            <details class="accounting-mockup-menu">
                <summary><x-filament::icon icon="heroicon-o-arrow-up-tray" /> Export all</summary>
                <div class="accounting-mockup-popover">
                    @foreach(['csv'=>'CSV','xlsx'=>'Excel','pdf'=>'PDF'] as $format=>$label)
                        <a href="{{ route($downloadRoute,$params+['format'=>$format]) }}">{{ $label }}</a>
                    @endforeach
                </div>
            </details>
        </form>
    @endif
</header>
<nav class="accounting-mockup-tabs" aria-label="Accounting reports">
    @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loans'] as $tab=>$label)
        <a @if($report===$tab) aria-current="page" @endif href="{{ route($nativeAccounting ? $pageRoute : ($tab==='loans'?'accounting.loans':'accounting.reports'),['report'=>$tab,'business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']]) }}">{{ $label }}</a>
    @endforeach
</nav>
