@php
    $scope = ['business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']];
    $initial = $report==='loans' ? \App\Http\Controllers\AccountingWorkbookController::loans($workbookLoans,$filters) : \App\Http\Controllers\AccountingWorkbookController::project($report,$columns,$rows,$businessProfit);
    $initial['filterOptions'] = \App\Http\Controllers\AccountingWorkbookController::filterOptions((int) $businessId);
@endphp
@include('accounting.workbook-styles')
<section class="book vxa-book" wire:ignore data-vx-no-pagination data-tab="{{ $report }}" data-pref="{{ auth()->id() }}"
    data-url="{{ route('accounting.workbook',['sheet'=>'sales']) }}" data-today="{{ now('America/Chicago')->toDateString() }}"
    data-group="{{ $filters['group']??'' }}">
    <template data-icons>
        @foreach(['chart'=>'chart-bar','cash'=>'banknotes','check'=>'check-badge','scale'=>'scale','receipt'=>'receipt-percent','gift'=>'gift','video'=>'video-camera','cube'=>'cube','building'=>'building-office-2','percent'=>'chart-pie','users'=>'user-group','trend'=>'arrow-trending-up','more'=>'ellipsis-horizontal-circle','card'=>'credit-card'] as $name=>$heroicon)
            <span data-icon="{{ $name }}"><x-filament::icon :icon="'heroicon-o-'.$heroicon" /></span>
        @endforeach
    </template>
    <header class="book-heading">
        <div class="vxa-title">
            <span class="vxa-title-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-chart-bar" /></span>
            <div>
                <h1>Accounting Reports <span class="vxa-crumb" aria-hidden="true">/</span> <span data-report-heading>{{ ucfirst($report) }}</span></h1>
                <p>Sales, payroll, loans, expenses and profitability for <strong data-business-name>{{ $businesses[$businessId] ?? '' }}</strong>.</p>
            </div>
        </div>
        <div class="book-exports" role="group" aria-label="Export reports">
            <button type="button" data-csv><x-filament::icon icon="heroicon-o-arrow-down-tray" class="h-4 w-4 shrink-0" aria-hidden="true" /> Download CSV</button>
            <button type="button" data-summary><x-filament::icon icon="heroicon-o-document-text" class="h-4 w-4 shrink-0" aria-hidden="true" /> Summary CSV</button>
            <a data-book href="{{ route('accounting.workbook',['sheet'=>'xlsx']+$scope) }}"><x-filament::icon icon="heroicon-o-table-cells" class="h-4 w-4 shrink-0" aria-hidden="true" /> Export workbook .xlsx</a>
            <a data-classic class="is-primary" href="{{ request()->fullUrlWithQuery(['classic'=>1]) }}"><x-filament::icon icon="heroicon-o-printer" class="h-4 w-4 shrink-0" aria-hidden="true" /> Original reports / PDF</a>
        </div>
    </header>
    <div class="tabs">
        <div class="vxa-tablist" role="group" aria-label="Accounting reports">
        @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loans','expenses'=>'Expenses'] as $id=>$name)
            <button type="button" data-sheet="{{ $id }}"><x-filament::icon :icon="(['sales'=>'heroicon-o-shopping-cart','payroll'=>'heroicon-o-banknotes','loans'=>'heroicon-o-credit-card','expenses'=>'heroicon-o-receipt-percent','profit'=>'heroicon-o-arrow-trending-up'])[$id]" class="h-4 w-4 shrink-0" aria-hidden="true" /> {{ $name }}</button>
        @endforeach
        </div>
        <div class="book-modes" role="group" aria-label="Report view">
            <button type="button" data-view-mode="dashboard" aria-pressed="false"><x-filament::icon icon="heroicon-o-presentation-chart-line" class="h-4 w-4 shrink-0" aria-hidden="true" /> Dashboard</button>
            <button type="button" data-view-mode="sheet" aria-pressed="true"><x-filament::icon icon="heroicon-o-table-cells" class="h-4 w-4 shrink-0" aria-hidden="true" /> Spreadsheet</button>
        </div>
    </div>
    <form class="bar vxa-filters">
        <label class="vxa-field"><span>Business</span>
        <select name="business" aria-label="Business">@foreach($businesses as $id=>$name)<option value="{{ $id }}" @selected($businessId==$id)>{{ $name }}</option>@endforeach</select></label>
        <div class="vxa-field"><span>Date range</span>
        <details class="book-date"><summary><x-filament::icon icon="heroicon-o-calendar-days" class="h-4 w-4 shrink-0" aria-hidden="true" /> <span data-date-label>{{ $filters['from'] }} – {{ $filters['until'] }}</span></summary><div>
        <select aria-label="Date range" data-period><option>Custom</option>@foreach(['Today','Yesterday','This week','Last week','This month','Last month','This quarter','This year','Last year','All time'] as $period)<option>{{ $period }}</option>@endforeach</select>
        <input required aria-label="From" type="date" name="from" value="{{ $filters['from'] }}">
        <input required aria-label="Through" type="date" name="until" value="{{ $filters['until'] }}">
        <button class="primary"><x-filament::icon icon="heroicon-o-check" class="h-4 w-4 shrink-0" aria-hidden="true" /> Apply</button>
        </div></details></div>
        <button class="primary vxa-apply"><x-filament::icon icon="heroicon-o-funnel" class="h-4 w-4 shrink-0" aria-hidden="true" /> Apply</button>
        @if(\App\Filament\Pages\AccountingExpenses::canAccess())
        <a data-editor class="vxa-filters-end" href="{{ route('filament.admin.pages.accounting-reports', ['report'=>'profit','expense_month'=>substr($filters['until'],0,7)]+$scope) }}"><x-filament::icon icon="heroicon-o-cog-6-tooth" class="h-4 w-4 shrink-0" aria-hidden="true" /> Manage expenses</a>
        @endif
    </form>
    <div class="book-kpis" data-kpis aria-label="Filtered financial totals" hidden></div>

    <div class="bar vxa-toolbar">
        <label class="vxa-search"><x-filament::icon icon="heroicon-o-magnifying-glass" class="h-4 w-4 shrink-0" aria-hidden="true" /><input type="search" aria-label="Search worksheet" placeholder="Search records…" data-find></label>
        <span class="bar" data-filters></span>
        <div class="book-group-bar"><span>Group by</span><div class="book-quick-groups" data-quick-groups></div></div>
        <select aria-label="Group by" data-grouping></select>
        <span class="vxa-toolbar-end">
        <button type="button" data-expand><x-filament::icon icon="heroicon-o-chevron-double-down" class="h-4 w-4 shrink-0" aria-hidden="true" /> Expand all</button><button type="button" data-collapse><x-filament::icon icon="heroicon-o-chevron-double-up" class="h-4 w-4 shrink-0" aria-hidden="true" /> Collapse all</button>
        <button type="button" data-reset title="Reset filters &amp; layout"><x-filament::icon icon="heroicon-o-arrow-path" class="h-4 w-4 shrink-0" aria-hidden="true" /> Reset</button>
        <details class="book-more"><summary><x-filament::icon icon="heroicon-o-adjustments-horizontal" class="h-4 w-4 shrink-0" aria-hidden="true" /> More</summary><div>
        <select aria-label="Expand to level" data-level></select>
        <button type="button" data-full><x-filament::icon icon="heroicon-o-arrows-pointing-out" class="h-4 w-4 shrink-0" aria-hidden="true" /> Full screen</button>
        </div></details>
        </span>
    </div>
    <div data-note></div>
    <div data-empty hidden role="status"></div>
    <section class="book-dashboard" data-dashboard aria-label="Report summary" hidden></section>
    <div class="viewport" role="grid" tabindex="0" aria-label="Accounting worksheet" aria-readonly="true">
        <div class="gridline head"></div><div data-body></div><div class="gridline foot">Filtered total</div>
    </div>
    <output aria-live="polite"></output>



    @if($report==='sales')
        @php
            $salesTotals = \App\Support\AccountingSalesWorkbook::totals($rows);
        @endphp
        <noscript>Enable JavaScript for the interactive grid or use Original reports. Initial gross revenue {{ \App\Support\AccountingDisplay::money($salesTotals['sales_revenue']) }}</noscript>
    @endif
    <script type="application/json">{!! json_encode($initial, JSON_HEX_TAG|JSON_HEX_AMP|JSON_THROW_ON_ERROR) !!}</script>
</section>
<script src="{{ asset('js/accounting-grid.js') }}?v=12" defer></script>
