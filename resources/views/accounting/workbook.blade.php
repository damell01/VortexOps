@php
    $scope = ['business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']];
    $initial = $report==='loans' ? \App\Http\Controllers\AccountingWorkbookController::loans($workbookLoans,$filters) : \App\Http\Controllers\AccountingWorkbookController::project($report,$columns,$rows,$businessProfit);
    $initial['filterOptions'] = \App\Http\Controllers\AccountingWorkbookController::filterOptions((int) $businessId);
    $initial['formulas'] = \App\Http\Controllers\AccountingWorkbookController::formulas($report);
@endphp
<style>
.vx-accounting .book{
 --line:var(--report-border,#ded8ed);--bg:var(--report-panel,#fff);--tint:var(--report-tint,#f6f1fc);
 --sheet-purple:#6820bd;--sheet-dark:#32164f;--sheet-band:#e9def8;--sheet-sub:#f4effb;
 --sheet-muted:var(--report-muted,#655c75);--sheet-text:#201333;
 color:inherit;font:14px/1.4 system-ui;position:relative;width:100%;max-width:100%;min-width:0;
}
.dark .vx-accounting .book{--sheet-band:#473060;--sheet-sub:#332640;--sheet-text:#f3eaff;--sheet-dark:#382052;--sheet-muted:#c6bbd8}
body:has(main.accounting-portal .book) main.accounting-portal{max-width:none;width:100%;padding-inline:clamp(12px,2vw,32px);grid-template-columns:minmax(0,1fr)}
.book:fullscreen{padding:16px;overflow:auto;background:var(--bg)}
.book .book-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:0 0 12px;padding:4px 0}
.book .book-title{display:flex;align-items:center;gap:10px}
.book .book-title h2{font-size:clamp(20px,2vw,28px);font-weight:750;margin:0;letter-spacing:-.025em;line-height:1.2}
.book .book-title-icon,.book .book-metric-icon{display:grid;place-items:center;width:36px;height:36px;flex:0 0 36px;border-radius:9px;background:var(--tint);color:var(--sheet-purple)}
.dark .book .book-title-icon,.dark .book .book-metric-icon{color:#d8bbff}
.book .book-title-icon svg,.book .book-metric-icon svg{width:21px;height:21px}
.book .book-modes{display:flex;align-items:center;border:1px solid var(--line);border-radius:9px;background:var(--bg);padding:2px;gap:2px}
.book .book-modes button{display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border:0;border-radius:7px;background:transparent;color:inherit;font-size:13px;font-weight:650;cursor:pointer}
.book .book-modes button[aria-pressed=true]{background:var(--sheet-purple);color:white}
.book .book-modes svg,.book .tabs svg,.book .bar svg{width:16px;height:16px;flex-shrink:0}
.book .tabs{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin:0 0 12px;padding:0 0 10px;border-bottom:1px solid var(--line)}
.book .tabs button{display:inline-flex;align-items:center;gap:8px;border:1px solid var(--line);background:var(--bg);color:inherit;padding:8px 16px;border-radius:8px;font:inherit;font-size:13px;font-weight:650;cursor:pointer;white-space:nowrap;box-shadow:0 2px 4px #31114d07}
.book .tabs [aria-pressed=true],.book .bar .primary,.book .book-export-menu>summary{background:linear-gradient(135deg,#7629d1,#5711a5);color:white;border-color:#6520b8}
.book .book-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,166px),1fr));gap:10px;margin:0 0 14px}
.book .book-kpis[hidden]{display:none}
.book .book-kpis>div{display:flex;align-items:center;gap:10px;padding:11px 12px;min-width:0;min-height:68px;box-sizing:border-box;border:1px solid var(--line);border-radius:10px;background:var(--bg);box-shadow:0 2px 5px #30134a09}
.book .book-kpis .metric-copy{display:grid;gap:3px;min-width:0}
.book .book-kpis .metric-copy span{font-size:12px;font-weight:600;line-height:1.25}
.book .book-kpis strong{font-size:clamp(16px,1.45vw,23px);font-weight:750;letter-spacing:-.025em;line-height:1.2;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.book .book-kpis .metric-highlight{border-color:#b6e4cf;background:#edf9f3;color:#124a32}
.dark .book .book-kpis .metric-highlight{border-color:#315c47;background:#173529;color:#bde9ce}
.book .book-kpis .metric-highlight .book-metric-icon{background:#d9f1e6;color:#16643f}
.dark .book .book-kpis .metric-highlight .book-metric-icon{background:#25503a;color:#bde9ce}
.book .bar{display:flex;align-items:center;flex-wrap:wrap;gap:7px;padding:4px 0;margin:0}
.book .bar[data-filters]{padding:0;gap:7px}
.book .bar :is(button,input,select,summary,a){display:inline-flex;align-items:center;gap:6px;min-height:36px;box-sizing:border-box;border:1px solid var(--line);border-radius:7px;padding:6px 10px;background:var(--bg);color:inherit;font:inherit;font-size:12px;font-weight:550;text-decoration:none;max-width:100%;cursor:pointer;white-space:nowrap}
.book .bar input[type=search]{flex:0 1 200px;min-width:135px;font-weight:400;cursor:text}
.book .bar .primary{color:#fff}
.book .bar [data-reset]{margin-left:auto}
.book .bar button:disabled{opacity:.55;cursor:not-allowed}
.book details{position:relative}
.book .bar details>summary{list-style:none;display:flex;gap:8px}
.book .bar details>summary::-webkit-details-marker{display:none}
.book .bar details>summary::after{content:'';width:7px;height:7px;border-right:1.5px solid currentColor;border-bottom:1.5px solid currentColor;transform:rotate(45deg);margin-left:auto;margin-top:-4px}
.book .bar details[open]>summary{border-color:var(--sheet-purple)}
.book details>div{position:absolute;top:calc(100% + 5px);left:0;z-index:20;min-width:min(245px,80vw);max-height:min(380px,65vh);overflow:auto;background:var(--bg);border:1px solid var(--line);border-radius:9px;box-shadow:0 8px 24px #26164526;padding:10px}
.book details:not([open])>div{display:none}
.book .book-date>div{display:grid;gap:8px}
.book .book-date>summary::before{content:'Date range: ';font-weight:650}
.book .book-date input,.book .book-date select{width:100%}
.book .book-export-menu>div,.book .book-more>div{left:auto;right:0;display:grid;gap:6px}
.book .book-export-menu>div>*{width:100%;justify-content:flex-start}
.book .book-export-menu>summary{font-size:13px;font-weight:650;color:#fff}
.book .book-export-menu button[hidden]{display:none}
.book [data-filters] details>div>input[type=search]{width:100%;min-width:0;margin-bottom:6px}
.book [data-filters] details section{max-height:240px;overflow:auto}
.book details label{display:flex;align-items:center;gap:8px;padding:6px 4px;font-size:13px;font-weight:400;white-space:normal;cursor:pointer}
.book details label:hover{background:var(--sheet-sub)}
.book [data-filters] input[type=checkbox]{accent-color:var(--sheet-purple);width:16px;height:16px;min-height:16px;padding:0;flex-shrink:0}
.book .sheet-filter-actions{display:flex;flex-wrap:wrap;gap:5px;border-top:1px solid var(--line);padding-top:8px;margin-top:6px}
.book .sheet-filter-actions button:last-child{margin-left:auto;background:var(--sheet-purple);color:white}
.book .book-quick-groups{display:flex;flex-wrap:wrap;gap:4px;margin-top:5px}
.book .book-quick-groups button[aria-pressed=true]{background:var(--sheet-purple);color:white}
.book .sheet-filter-empty{padding:8px;color:var(--sheet-muted)}
.book [data-note]{font-size:12px;color:var(--sheet-muted);padding:6px 0 9px;line-height:1.4}
.book .book-sheet-frame{margin-top:3px;border:1px solid var(--line);border-radius:10px;background:var(--bg);box-shadow:0 2px 7px #30134a0b;min-width:0;overflow:hidden}
.book .viewport{height:min(clamp(260px,calc(100dvh - 320px),1000px),var(--sheet-content-height,500px));overflow:auto;position:relative;user-select:none;overflow-anchor:none;scrollbar-width:thin;scrollbar-color:#a48ac9 transparent}
.book .viewport.is-empty{height:auto}
.book .gridline{display:flex;min-width:100%;width:max-content;height:var(--row-height,33px);background:var(--bg)}
.book .gridline>*{display:flex;align-items:center;gap:4px;flex:none;position:relative;box-sizing:border-box;border-right:1px solid var(--line);border-bottom:1px solid var(--line);padding:5px 9px;overflow:hidden;white-space:nowrap;font-variant-numeric:tabular-nums;font-size:13px}
.book .gridline .cell-text{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}
.book .gridline .cell-number{justify-content:flex-end}
.book .gridline>:first-child{position:sticky;left:0;z-index:2;background:inherit;box-shadow:1px 0 var(--line)}
.book .gridline.head,.book .gridline.foot{position:sticky;z-index:5;top:0;background:var(--sheet-dark);color:#fff;font-weight:700}
.book .gridline.head{height:44px;cursor:pointer}
.book .gridline.head>*{font-size:12px;line-height:1.2;border-color:#ffffff2b;white-space:normal}
.book .gridline.head .cell-text{white-space:normal;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}
.book .gridline.head .sort-mark{font-size:11px;opacity:.8;margin-left:auto;flex-shrink:0}
.book .gridline.foot{top:auto;bottom:0}
.book .gridline.foot>*{border-color:#ffffff2b;font-size:13px}
.book .gridline.group.depth-0{background:var(--sheet-band);font-weight:750}
.book .gridline.group.depth-1,.book .gridline.group.depth-2,.book .gridline.group.depth-3{background:var(--sheet-sub);font-weight:650}
.book .gridline:not(.group):not(.head):not(.foot):nth-child(even){background:color-mix(in srgb,var(--bg) 94%,var(--sheet-band))}
.book .gridline:not(.head):not(.foot):hover{background:var(--tint)}
.book .gridline .selected{box-shadow:inset 0 0 0 2px #8552d9;background:var(--tint)}
.book .gridline i{position:absolute;right:0;top:0;width:7px;height:100%;cursor:col-resize}
.book .gridline button{display:grid;place-items:center;flex:none;width:22px;height:24px;margin:0 2px 0 0;padding:0;border:0;background:transparent;color:inherit;font-size:16px;font-weight:750;cursor:pointer}
.book .gridline .sheet-indent{display:block;flex:none;height:18px;border-bottom:1px solid var(--line);background:repeating-linear-gradient(to right,transparent 0,transparent 7px,var(--line) 7px,var(--line) 8px,transparent 8px,transparent 16px)}
.book .gridline .sheet-indent[style="width: 0px;"]{display:none}
.book .gridline .negative{color:#b42332}
.book .gridline .positive{color:#16683e;font-weight:700}
.dark .book .gridline .negative{color:#fca5a5}.dark .book .gridline .positive{color:#86efac}
.book .gridline.foot .negative{color:#ffb4b4}.book .gridline.foot .positive{color:#bbf7d0}
.book .status-badge{display:inline-block;padding:2px 7px;border-radius:999px;background:var(--tint);color:inherit;font-size:11px;font-weight:650}
.book .status-badge.is-complete{background:#dcf5e8;color:#145b36}
.dark .book .status-badge.is-complete{background:#234d37;color:#bcf5d3}
.book output{display:block;min-height:24px;padding:9px 12px;font-size:12px;color:var(--sheet-muted);border-top:1px solid var(--line)}
.book [data-empty]{padding:16px;background:var(--bg);color:var(--sheet-muted)}
.book [hidden]{display:none!important}
.book[data-view=dashboard] .viewport{display:none}
.book .book-dashboard{margin:0;background:var(--bg);padding:14px;min-width:0}
.book .book-dashboard h3{margin:0;font-size:16px;font-weight:700}
.book .dashboard-note{font-size:12px;color:var(--sheet-muted);margin:5px 0 12px}
.book .dashboard-visuals{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(0,1fr);gap:10px;margin-bottom:14px}
.book .dashboard-chart{border:1px solid var(--line);border-radius:8px;padding:12px;min-width:0}
.book .dashboard-chart h4{font-size:13px;font-weight:700;margin:0 0 8px}
.book .dashboard-bar-row{margin:7px 0}
.book .dashboard-bar-label,.book .dashboard-total-line{display:flex;justify-content:space-between;align-items:center;gap:8px;font-size:13px}
.book .dashboard-bar-label span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.book .dashboard-bar-label strong,.book .dashboard-total-line strong{white-space:nowrap;font-variant-numeric:tabular-nums}
.book .dashboard-track{height:7px;border-radius:4px;background:var(--sheet-sub);margin-top:4px;overflow:hidden}
.book .dashboard-fill{height:100%;border-radius:4px;background:#7834cf}
.book .dashboard-fill.loss{background:#b91c1c}
.book .dashboard-total-line{padding:7px 0;border-bottom:1px solid var(--line)}
.book .dashboard-total-line:last-child{border-bottom:0}
.book .dashboard-table{overflow:auto;border:1px solid var(--line);border-radius:8px}
.book .dashboard-table table{width:100%;border-collapse:collapse;font-variant-numeric:tabular-nums;font-size:13px}
.book .dashboard-table :is(th,td){padding:8px 10px;border-bottom:1px solid var(--line);white-space:nowrap;text-align:right}
.book .dashboard-table th:first-child{text-align:left}
.book .dashboard-table thead,.book .dashboard-table tfoot{background:var(--sheet-dark);color:#fff;font-weight:700}
.book .dashboard-table button{background:transparent;color:inherit;border:0;text-align:left;font-weight:650;cursor:pointer;text-decoration:underline;text-underline-offset:3px}
.book .dashboard-table tbody tr:hover{background:var(--sheet-sub)}
.book :is(button,a,input,select,summary,[tabindex]):focus-visible{outline:2px solid #9a6de0;outline-offset:2px}
@media(max-width:700px){
 .book .book-kpis{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px}
 .book .book-kpis>div{padding:8px;min-height:64px;gap:7px}
 .book .book-metric-icon{width:29px;height:29px;flex-basis:29px}
 .book .book-kpis strong{font-size:16px}
 .book .tabs{flex-wrap:nowrap;overflow-x:auto;padding-bottom:8px}
 .book .tabs button,.book .book-modes button,.book .bar :is(button,input,select,summary,a){min-height:44px}
 .book .bar input[type=search]{flex:1 1 100%}
 .book .bar [data-reset]{margin-left:0}
 .book .dashboard-visuals{grid-template-columns:1fr}
 .book .book-export-menu>div,.book .book-more>div{left:0;right:auto}
}
@media print{.book .bar,.book .tabs,.book .book-modes,.book .book-formula{display:none!important}}
.book .gridline .has-formula{cursor:pointer}
.book .gridline .has-formula .cell-text{text-decoration:underline dotted color-mix(in srgb,currentColor 45%,transparent);text-underline-offset:3px}
.book .book-formula{position:fixed;right:16px;bottom:16px;z-index:40;width:min(420px,calc(100vw - 32px));max-height:min(70vh,560px);overflow:auto;box-sizing:border-box;padding:14px 16px;border:1px solid #bca5df;border-radius:12px;background:var(--bg);color:inherit;box-shadow:0 14px 36px #1d0b3540}
.book .book-formula header{display:flex;justify-content:space-between;align-items:flex-start;gap:10px}
.book .book-formula h3{margin:0;font-size:15px;font-weight:750}
.book .book-formula header p{margin:2px 0 0;font-size:12px;color:var(--sheet-muted)}
.book .book-formula header button{border:1px solid var(--line);border-radius:7px;background:var(--bg);color:inherit;padding:5px 10px;font-size:12px;font-weight:650;cursor:pointer}
.book .book-formula .formula-value{margin:8px 0 4px;font-size:22px;font-weight:750;font-variant-numeric:tabular-nums;letter-spacing:-.02em}
.book .book-formula .formula-rule{margin:6px 0;font-size:12px;line-height:1.45;color:var(--sheet-muted)}
.book .book-formula .formula-terms{list-style:none;margin:6px 0;padding:0;border:1px solid var(--line);border-radius:8px;overflow:hidden}
.book .book-formula .formula-terms li{display:grid;grid-template-columns:1.2em minmax(0,1fr) auto;gap:8px;padding:6px 9px;font-size:13px;border-bottom:1px solid var(--line)}
.book .book-formula .formula-terms li:last-child{border-bottom:0}
.book .book-formula .formula-terms strong{font-variant-numeric:tabular-nums;white-space:nowrap}
.book .book-formula .formula-terms .formula-result{background:var(--sheet-sub);font-weight:700}
.book .book-formula .formula-sign{color:var(--sheet-muted);font-weight:700}
.book .book-formula .formula-link{display:inline-block;margin-top:6px;font-size:13px;font-weight:650;color:inherit;text-decoration:underline;text-underline-offset:3px}

.book .tabs{gap:0;padding:0;margin-bottom:12px}
.book .tabs button{border:0;border-bottom:3px solid transparent;border-radius:0;background:transparent;box-shadow:none;font-size:14px;padding:10px 16px}
.book .tabs button[aria-pressed=true]{color:var(--accent);border-color:currentColor;background:transparent}
.book{--accent:#6920bd;--heading-bg:#e9eaf0}
.dark .book{--accent:#d8baff;--heading-bg:#383444}
.book .bar button[aria-pressed=true],.book .bar .book-export-menu>summary{background:var(--sheet-purple);color:white}
.book [data-related],.book [data-streamer-tools]{margin-bottom:10px}
.book .book-kpis>div{border-radius:7px;box-shadow:none}
.book .book-kpis .book-metric-icon{display:none}
.book .book-kpis .metric-highlight{background:var(--sheet-sub);border-color:var(--line);color:var(--accent)}
.book .gridline.head,.book .gridline.foot{background:var(--heading-bg);color:var(--sheet-text)}
.book .gridline.foot{background:var(--sheet-band)}
.book .gridline.head>*,.book .gridline.foot>*{border-color:var(--line)}
.book .gridline.foot .negative{color:#b91c1c}
.book .gridline.foot .positive{color:#166534}
.dark .book .gridline.foot .negative{color:#ffb4b4}
.dark .book .gridline.foot .positive{color:#bbf7d0}
.book .gridline button.drill{width:auto;font:inherit;color:var(--accent);text-decoration:underline;text-underline-offset:3px}
.book .book-heading form{min-width:0}
@media(max-width:700px){
 .book .book-heading form{width:100%}
 .book .bar .book-date>div,.book .bar .book-export-menu>div{left:0;right:auto;max-width:calc(100vw - 56px)}
 .book .book-date{flex-basis:100%}
 .book .bar details[open]{position:static}
 .book .bar details[open]>div{position:fixed;top:auto;bottom:12px;left:5vw;right:5vw;width:auto;max-width:none;z-index:50}
 .book .bar .book-date>summary::before{display:none}
}

.book .book-tools{gap:8px}
.book .book-tools input[type=search]{flex:1 1 160px;max-width:340px;min-width:0}
.book .book-tools .book-more{margin-left:auto}
.book .book-tools [aria-expanded=true]{border-color:var(--accent);color:var(--accent);background:var(--sheet-sub)}
.book .book-filter-panel{margin:6px 0;padding:10px;background:var(--sheet-sub);border-radius:8px}
.book .book-levels{width:100%;border-top:1px solid var(--line);padding-top:10px;margin-top:4px}
.book .book-group-bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-size:12px}
.book .book-quick-groups{margin:0}
.book [data-streamer-tools],.book [data-related]{gap:8px;padding:6px 0;margin-bottom:12px}
.book [data-worker]{min-width:min(220px,100%);margin-right:8px}
.book[data-roomy] .gridline>*{padding-inline:12px}
.book[data-roomy] .book-kpis>div{padding:14px}
.book[data-roomy] .gridline button{height:32px;min-width:30px}
@media(max-width:700px){
 .book .book-heading{gap:8px;margin-bottom:6px}
 .book .book-heading .bar{display:grid;grid-template-columns:minmax(0,1fr) auto}
 .book .book-heading .bar .book-date{grid-column:1/-1}
 .book .book-heading .bar .book-export-menu{grid-column:1/-1}
 .book .book-heading .bar .book-export-menu>summary{justify-content:center}
 .book .book-heading .book-modes{margin:0;width:100%}
 .book .book-modes button{flex:1;justify-content:center}
 .book .book-kpis{display:flex;overflow-x:auto;scroll-snap-type:x proximity;margin-bottom:6px}
 .book .book-kpis>div{flex:0 0 45%;scroll-snap-align:start}
 .book .book-kpis .metric-highlight{order:-1}
 .book .book-tools{display:grid;grid-template-columns:minmax(0,1fr) auto auto;gap:5px}
 .book .book-tools input[type=search]{width:100%}
 .book .book-tools :is(button,summary){padding-inline:8px}
 .book .book-filter-panel :is(select,[data-filters]){width:100%}
 .book .book-filter-panel [data-filters]>details{flex:1 1 135px;min-width:0}
 .book .book-filter-panel summary{white-space:normal;overflow-wrap:anywhere}
 .book .book-filter-panel [data-reset]{margin-left:0}
 .book [data-worker]{width:100%;margin:0}
 .book [data-streamer-tools]{display:grid;grid-template-columns:repeat(3,minmax(0,1fr))}
 .book [data-streamer-tools] :is(select,[data-month-reset]){grid-column:1/-1}
 .book [data-streamer-tools] [data-month-reset]{justify-self:start;min-height:34px;padding-inline:10px}
 .book [data-streamer-tools] button{overflow-wrap:anywhere;min-width:0}
 .book [data-streamer-tools] button{flex:1;justify-content:center;white-space:normal;padding-inline:5px}
 .book [data-note]{font-size:11px}
}
</style>
<section class="book" wire:ignore data-vx-no-pagination data-tab="{{ $report }}" data-pref="{{ auth()->id() }}"
    data-url="{{ route('accounting.workbook',['sheet'=>'sales']) }}" data-today="{{ now('America/Chicago')->toDateString() }}"
    data-group="{{ $filters['group']??'' }}" data-center="{{ route('filament.admin.pages.accounting-reports') }}">
    <div class="book-heading">
        <div class="book-title"><span class="book-title-icon"><x-filament::icon icon="heroicon-o-chart-bar" aria-hidden="true" /></span><h2 data-report-heading>{{ ['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loans'][$report] ?? ucfirst($report) }}</h2></div>
        <form class="bar" style="margin-left:auto">
            <select name="business" aria-label="Business">@foreach($businesses as $id=>$name)<option value="{{ $id }}" @selected($businessId==$id)>{{ $name }}</option>@endforeach</select>
            <select data-year aria-label="Full calendar year"><option value="">Year</option></select>
            <details class="book-date"><summary><span data-date-label>{{ $filters['from'] }} – {{ $filters['until'] }}</span></summary><div>
            <select aria-label="Date range" data-period><option>Custom</option>@foreach(['Today','Yesterday','This week','Last week','This month','Last month','This quarter','This year','Last year','All time'] as $period)<option>{{ $period }}</option>@endforeach</select>
            <input required aria-label="From" type="date" name="from" value="{{ $filters['from'] }}">
            <input required aria-label="Through" type="date" name="until" value="{{ $filters['until'] }}">
            <button class="primary"><x-filament::icon icon="heroicon-o-check" class="h-4 w-4 shrink-0" aria-hidden="true" /> Apply</button>
            </div></details>

            <details class="book-export-menu"><summary><x-filament::icon icon="heroicon-o-arrow-down-tray" aria-hidden="true" /> Export workbook</summary><div>
                <button type="button" data-csv>Filtered rows · CSV</button>
                <button type="button" data-summary>Grouped totals · CSV</button>
                <button type="button" data-detail-export hidden>Payment / expense details · CSV</button>
                <a data-book href="{{ route('accounting.workbook',['sheet'=>'xlsx']+$scope) }}">All reports · Excel</a>
            </div></details>
        </form>
        <div class="book-modes" role="group" aria-label="Report view">
            <button type="button" data-view-mode="dashboard" aria-pressed="false"><x-filament::icon icon="heroicon-o-squares-2x2" aria-hidden="true" /> Dashboard</button>
            <button type="button" data-view-mode="sheet" aria-pressed="true"><x-filament::icon icon="heroicon-o-table-cells" aria-hidden="true" /> Spreadsheet</button>
        </div>
    </div>
    <div class="tabs" role="group" aria-label="Accounting reports">
        @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loans','expenses'=>'Expenses','streamer'=>'Streamer detail'] as $id=>$name)
            <button type="button" data-sheet="{{ $id }}">{{ $name }}</button>
        @endforeach
    </div>
    <div class="bar" data-related hidden role="group" aria-label="Related reports">
        <button type="button" data-related-sheet="sales">Sales &amp; shows</button>
        <button type="button" data-related-sheet="refunds">Refunds &amp; shipping</button>
        <button type="button" data-related-sheet="payroll">Payroll transactions</button>
        <button type="button" data-related-sheet="fulfillment">Fulfillment</button>
    </div>
    <div class="bar" data-streamer-tools hidden>
        <select data-worker aria-label="Select streamer"></select>
        <button type="button" data-month-reset hidden aria-label="Show full date range"></button>
        <button type="button" data-detail="sales">Shows / Work</button>
        <button type="button" data-detail="payroll">Transactions</button>
        <button type="button" data-detail="profit">Monthly totals</button>
    </div>
    @foreach(['money'=>'heroicon-o-banknotes','cost'=>'heroicon-o-cube','rate'=>'heroicon-o-calculator','time'=>'heroicon-o-clock','count'=>'heroicon-o-rectangle-stack','tips'=>'heroicon-o-gift','profit'=>'heroicon-o-arrow-trending-up','balance'=>'heroicon-o-credit-card'] as $key=>$icon)
        <template data-metric-icon="{{ $key }}"><x-filament::icon :icon="$icon" aria-hidden="true" /></template>
    @endforeach
    <div class="book-kpis" role="region" tabindex="0" data-kpis aria-label="Filtered financial totals" hidden></div>
    <div class="bar book-tools">
        <input type="search" aria-label="Search worksheet" placeholder="Search records…" data-find>
        <button type="button" data-toggle-filters aria-controls="worksheet-filters" aria-expanded="false">
            <x-filament::icon icon="heroicon-o-funnel" aria-hidden="true" />
            <span data-filter-label>Filters</span>
        </button>
        <details class="book-more"><summary>Options</summary><div>
        <button data-full><x-filament::icon icon="heroicon-o-arrows-pointing-out" class="h-4 w-4 shrink-0" aria-hidden="true" /> Full screen</button>
        <a data-history href="{{ route('filament.admin.pages.accounting-reports',['history'=>1,'business'=>$businessId]) }}"><x-filament::icon icon="heroicon-o-document-text" aria-hidden="true" /> Historical workbook</a>
        <a data-classic href="{{ request()->fullUrlWithQuery(['classic'=>1]) }}"><x-filament::icon icon="heroicon-o-document-chart-bar" class="h-4 w-4 shrink-0" aria-hidden="true" /> Original reports / PDF</a>
        @if(\App\Filament\Pages\AccountingExpenses::canAccess())
        <a data-editor href="{{ route('filament.admin.pages.accounting-reports', ['report'=>'profit','expense_month'=>substr($filters['until'],0,7)]+$scope) }}"><x-filament::icon icon="heroicon-o-cog-6-tooth" class="h-4 w-4 shrink-0" aria-hidden="true" /> Manage expenses</a>
        @endif
        </div></details>
    </div>
    <div class="bar book-filter-panel" id="worksheet-filters" role="group" aria-label="Worksheet filters" hidden>
        <select data-person aria-label="Streamer or worker"><option value="">All streamers / workers</option></select>
        <select aria-label="Group by" data-grouping></select>
        <span class="bar" data-filters></span>
        <button type="button" data-reset><x-filament::icon icon="heroicon-o-arrow-path" aria-hidden="true" /> Reset filters</button>
        <div class="bar book-levels">
        <button data-expand><x-filament::icon icon="heroicon-o-chevron-double-down" class="h-4 w-4 shrink-0" aria-hidden="true" /> Expand all</button><button data-collapse><x-filament::icon icon="heroicon-o-chevron-double-up" class="h-4 w-4 shrink-0" aria-hidden="true" /> Collapse all</button>
        <select aria-label="Expand to level" data-level></select>
        <div class="book-group-bar"><strong>Quick groups</strong><div class="book-quick-groups" data-quick-groups></div></div>
        </div>
    </div>
    <div data-note></div>
    <div class="book-sheet-frame">
    <div data-empty hidden role="status"></div>
    <section class="book-dashboard" data-dashboard aria-label="Report summary" hidden></section>
    <div class="viewport" role="grid" tabindex="0" aria-label="Accounting worksheet" aria-readonly="true">
        <div class="gridline head"></div><div data-body></div><div class="gridline foot">Filtered total</div>
    </div>
    <output aria-live="polite"></output>
    </div>
    <aside class="book-formula" data-formula hidden role="region" aria-live="polite" aria-label="How this figure was calculated"></aside>



    @if($report==='sales')
        @php
            $salesTotals = \App\Support\AccountingSalesWorkbook::totals($rows);
        @endphp
        <noscript>Enable JavaScript for the interactive grid or use Original reports. Initial gross revenue {{ \App\Support\AccountingDisplay::money($salesTotals['sales_revenue']) }}</noscript>
    @endif
    <script type="application/json">{!! json_encode($initial, JSON_HEX_TAG|JSON_HEX_AMP|JSON_THROW_ON_ERROR) !!}</script>
</section>
<script src="{{ asset('js/accounting-grid.js') }}?v=18" defer></script>
