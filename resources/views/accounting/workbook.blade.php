@php
    $scope = ['business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']];
    $initial = $report==='loans' ? \App\Http\Controllers\AccountingWorkbookController::loans($workbookLoans,$filters) : \App\Http\Controllers\AccountingWorkbookController::project($report,$columns,$rows,$businessProfit);
@endphp
<style>
.vx-accounting .book{--line:var(--report-border,#dbd6e5);--bg:var(--report-panel,white);--tint:var(--report-tint,#f5f0fc);background:var(--bg);font:14px/1.4 system-ui;position:relative;max-width:100%;min-width:0;contain:inline-size}
.book:fullscreen{padding:12px;overflow:auto}
.book .bar,.book .tabs{display:flex;align-items:center;flex-wrap:wrap;gap:6px;padding:6px 0}
.book .bar :is(button,input,select,summary,a),.book .tabs button{border:1px solid var(--line);border-radius:6px;padding:6px 9px;cursor:pointer;color:inherit;background:var(--bg);font:inherit;text-decoration:none}
.book .bar .primary,.book .tabs [aria-pressed=true]{color:white;background:#6434b8}
.book details{position:relative}.book details>div{position:absolute;z-index:15;top:100%;left:0;min-width:210px;max-height:260px;overflow:auto;background:var(--bg);box-shadow:0 5px 20px #26164530;border:1px solid var(--line);padding:10px}
.book details label{display:flex;gap:7px;padding:4px;align-items:center}
.book .viewport{height:clamp(280px,60vh,960px);overflow:auto;position:relative;border:1px solid var(--line);user-select:none;overflow-anchor:none}
.book .gridline{display:flex;min-width:100%;width:max-content;height:33px;background:var(--bg)}
.book .gridline>*{display:block;flex:none;position:relative;border-right:1px solid var(--line);border-bottom:1px solid var(--line);padding:6px 9px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-variant-numeric:tabular-nums}
.book .gridline>*:first-child{position:sticky;left:0;z-index:2;background:inherit}
.book .gridline.group,.book .gridline.head,.book .gridline.foot{background:var(--tint);font-weight:600}
.book .gridline.head{height:50px;cursor:pointer}.book .head small{display:block;font-size:11px}
.book .gridline.head,.book .gridline.foot{position:sticky;z-index:4;top:0}.book .gridline.foot{top:auto;bottom:0}
.book .gridline .selected{box-shadow:inset 0 0 0 2px #8552d9;background:var(--tint)}
.book .gridline i{position:absolute;right:0;top:0;width:7px;height:100%;cursor:col-resize}
.book .gridline button{padding:0 5px;margin-right:6px;border-radius:3px;background:var(--bg);color:inherit}
.book .gridline .negative{color:#c24148}.book .gridline em{display:inline-block;width:38px;font:11px system-ui;opacity:.65}
</style>
<section class="book" wire:ignore data-vx-no-pagination data-tab="{{ $report }}" data-pref="{{ auth()->id() }}"
    data-url="{{ route('accounting.workbook',['sheet'=>'sales']) }}" data-today="{{ now('America/Chicago')->toDateString() }}"
    data-group="{{ $filters['group']??'' }}">
    <form class="bar">
        <strong>Accounting workbook</strong>
        <select name="business" aria-label="Business">@foreach($businesses as $id=>$name)<option value="{{ $id }}" @selected($businessId==$id)>{{ $name }}</option>@endforeach</select>
        <select aria-label="Date range" data-period><option>Custom</option>@foreach(['Today','Yesterday','This week','Last week','This month','Last month','This quarter','This year','Last year','All time'] as $period)<option>{{ $period }}</option>@endforeach</select>
        <input required aria-label="From" type="date" name="from" value="{{ $filters['from'] }}">
        <input required aria-label="Through" type="date" name="until" value="{{ $filters['until'] }}">
        <button class="primary">Apply</button>
        <a data-classic href="{{ request()->fullUrlWithQuery(['classic'=>1]) }}">Original reports / PDF</a>
        @if(auth()->user()->isOwner() && !auth()->user()->isAccounting())
        <a data-editor href="{{ route('filament.admin.pages.accounting-reports', ['report'=>'profit','expense_month'=>substr($filters['until'],0,7)]+$scope) }}">Manage expenses</a>
        @endif
    </form>
    <div class="bar">
        <input type="search" aria-label="Search worksheet" placeholder="Search sheet" data-find>
        <span class="bar" data-filters></span>
        <select aria-label="Group by" data-grouping></select>
        <button data-expand>Expand all</button><button data-collapse>Collapse all</button>
        <select aria-label="Expand to level" data-level></select>
        <button data-reset>Reset</button><button data-full>Full screen</button>
    </div>
    <div data-note></div>
    <div class="viewport" role="grid" tabindex="0" aria-label="Accounting worksheet" aria-readonly="true">
        <div class="gridline head"></div><div data-body></div><div class="gridline foot">Filtered total</div>
    </div>
    <output aria-live="polite"></output>
    <div class="tabs">
        @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loans','expenses'=>'Expenses'] as $id=>$name)
            <button data-sheet="{{ $id }}">{{ $name }}</button>
        @endforeach
    </div>
    <div class="bar">
        <button class="primary" data-csv>Download CSV · details</button><button data-summary>Summary CSV</button>
        <a data-book href="{{ route('accounting.workbook',['sheet'=>'xlsx']+$scope) }}">Export workbook · business and dates (.xlsx)</a>
    </div>
    @if($report==='sales')
        @php
            $salesTotals = \App\Support\AccountingSalesWorkbook::totals($rows);
        @endphp
        <noscript>Enable JavaScript for the interactive grid or use Original reports. Initial gross revenue {{ \App\Support\AccountingDisplay::money($salesTotals['sales_revenue']) }}</noscript>
    @endif
    <script type="application/json">{!! json_encode($initial, JSON_HEX_TAG|JSON_HEX_AMP|JSON_THROW_ON_ERROR) !!}</script>
</section>
<script src="{{ asset('js/accounting-grid.js') }}?v=2" defer></script>
