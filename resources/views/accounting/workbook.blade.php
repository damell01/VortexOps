@php
    $scope = ['business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']];
    $initial = $report==='loans' ? \App\Http\Controllers\AccountingWorkbookController::loans($workbookLoans,$filters) : \App\Http\Controllers\AccountingWorkbookController::project($report,$columns,$rows,$businessProfit);
    $initial['filterOptions'] = \App\Http\Controllers\AccountingWorkbookController::filterOptions((int) $businessId);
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

/* Compact financial workspace, scoped to the interactive workbook. */
.vx-accounting .book{--sheet-purple:#6521b9;--sheet-band:#eee5fa;--sheet-total:#e2d1f8;--sheet-text:#271640;border-radius:10px;padding:12px;border:1px solid var(--line)}
.dark .vx-accounting .book{--sheet-band:#352549;--sheet-total:#493264;--sheet-text:#f2e9ff}
.book .book-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:8px}
.book .book-heading h2{font-size:22px;font-weight:750;margin:0;letter-spacing:-.025em}
.book .book-heading p{margin:2px 0;color:var(--report-muted,#625975);font-size:13px}
.book .book-exports{display:flex;gap:6px;flex-wrap:wrap}
.book .book-exports :is(button,a){border:1px solid var(--line);border-radius:7px;background:var(--bg);color:inherit;font-weight:600;padding:7px 12px;text-decoration:none}
.book .tabs{margin:0 0 8px;padding:0;gap:6px}
.book .tabs button{font-weight:650;padding:8px 16px}
.book .tabs [aria-pressed=true],.book .bar .primary{background:var(--sheet-purple);color:white;border-color:var(--sheet-purple)}
.book .bar{gap:8px;padding:5px 0}
.book .bar input[type=search]{min-width:min(100%,240px);flex:1}
.book .viewport{border-radius:8px;height:clamp(280px,64vh,960px)}
.book .gridline.head{background:var(--sheet-band);color:var(--sheet-text)}
.book .gridline.group{background:var(--sheet-band);font-weight:650}
.book .gridline.foot{background:var(--sheet-total);color:var(--sheet-text);font-weight:750}
.book .gridline>*{border-right-color:transparent}
.book .gridline button{border:0;background:transparent;font-weight:700}
.book .gridline:not(.head):not(.foot):hover{background:var(--sheet-band)}
.book [data-note]{font-size:12px;color:var(--report-muted,#625975);padding:5px 0}
.book output{display:block;font-size:12px;padding:8px 0}
.book :is(button,a,input,select,summary):focus-visible{outline:2px solid #9a6de0;outline-offset:2px}
@media(max-width:600px){.book .bar :is(button,input,select,summary),.book .tabs button{min-height:44px}.book .book-heading h2{font-size:19px}}

/* Reference layout: compact toolbar, single KPI strip and lavender worksheet bands. */
.vx-accounting .book{padding:8px 0;border:0;background:transparent}
.book .book-heading{padding:4px 0 10px}
.book .book-heading h2{font-size:25px}
.book .book-exports :is(button,a){color:var(--mockup-accent,#6521d0);border-color:var(--mockup-line,var(--line))}
.book .tabs button{border-color:var(--mockup-line,var(--line));border-radius:8px}
.book .tabs [aria-pressed=true]{background:linear-gradient(135deg,#7834df,#5413a6)}
.book .bar{gap:7px}
.book .viewport{background:var(--bg);border-color:var(--mockup-line,var(--line));border-radius:9px}
.book .gridline.head{height:50px}
.book .gridline.head small{display:none}
.book .gridline.head>*{display:flex;align-items:center;font-size:12px}
.book .gridline.head>*:not(:first-child){justify-content:flex-end}
.book .gridline.group{background:var(--sheet-band)}
.book .gridline em{display:none}
.book .gridline button{font-size:15px;min-width:24px}
.book .book-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));border:1px solid var(--mockup-line,var(--line));border-radius:9px;background:var(--bg);margin:8px 0;overflow:hidden}
.book .book-kpis>div{padding:10px 14px;border-inline-end:1px solid var(--line);min-width:0}
.book .book-kpis>div:last-child{border-inline-end:0}
.book .book-kpis span{display:block;font-size:12px;color:var(--report-muted)}
.book .book-kpis strong{display:block;font-size:18px;font-weight:750;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
@media(max-width:600px){.book .book-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}}

.book .book-quick-groups{display:flex;flex-wrap:wrap;gap:0}
.book .book-quick-groups button{border-radius:0;margin-inline-start:-1px;font-size:12px;font-weight:600}
.book .book-quick-groups button:first-child{border-radius:7px 0 0 7px;margin:0}
.book .book-quick-groups button:last-child{border-radius:0 7px 7px 0}
.book .book-quick-groups button[aria-pressed=true]{background:#6521b9;color:white;border-color:#6521b9}
.book .gridline.group.depth-0{background:var(--sheet-band);font-weight:750}
.book .gridline.group.depth-1,.book .gridline.group.depth-2{background:color-mix(in srgb,var(--bg) 60%,var(--sheet-band))}
.book .gridline .positive{color:#16743b;font-weight:700}
.dark .book .gridline .positive{color:#86efac}
.dark .book .gridline .negative{color:#fca5a5}
.book .book-kpis[hidden]{display:none}
.book .book-heading p{max-width:65ch}
.book .gridline.head>*{white-space:normal;line-height:1.15}
.book .gridline.head>*:first-child{justify-content:flex-start}
.book .book-group-bar{margin-top:5px}
@media(max-width:600px){.book .book-quick-groups button{border-radius:6px!important;margin:2px;min-height:44px}}

.book .book-avatar,.book .book-channel-mark{display:inline-flex;align-items:center;justify-content:center;flex:none;width:23px;height:23px;margin-inline:4px 7px;border-radius:50%;background:#e2d1f8;color:#4c168c;font-size:10px;font-weight:750;vertical-align:middle}
.book .book-channel-mark{border-radius:5px;font-size:16px}
.dark .book .book-avatar,.dark .book .book-channel-mark{background:#493264;color:#f2e9ff}
.book .gridline.foot{border-top:2px solid #9564cf}
.book .gridline.foot>*{font-variant-numeric:tabular-nums}
.book .book-exports :is(button,a):hover{background:var(--sheet-band)}
.dark .book .book-exports :is(button,a){color:#e2d1f8}
.book .bar select,.book .bar input{max-width:100%}
.book .book-heading{margin-bottom:4px}
.book .tabs button,.book .book-exports :is(button,a),.book .bar :is(button,a){display:inline-flex;align-items:center;gap:6px}.book :is(.tabs,.book-exports,.bar) svg{width:16px;height:16px;flex-shrink:0}
/* Spreadsheet reference: visible cell grid, worksheet tabs below data, compact controls. */
.book .viewport{border-radius:0;height:clamp(280px,64vh,960px)}
.book .gridline>*{border-right:1px solid var(--line);border-bottom:1px solid var(--line)}
.book .gridline.head{height:50px}
.book .gridline.head>*{display:block;text-align:left;padding-top:0}
.book .gridline.head small{display:block;text-align:center;background:var(--bg);color:var(--report-muted,#625975);font-size:11px;line-height:19px;margin:0 -9px 3px;border-bottom:1px solid var(--line)}
.book .gridline.head>*:first-child{padding-left:9px}
.book .gridline em{display:inline-block;width:28px;margin-right:6px;border-right:1px solid var(--line);text-align:center;font-style:normal}
.book .gridline button{border:1px solid var(--line);border-radius:3px;background:var(--bg);min-width:20px;line-height:18px;padding:0 3px}
.book .book-avatar,.book .book-channel-mark{display:none}
.book .tabs{margin:0;padding:4px 0;border-bottom:1px solid var(--line);gap:0}
.book .tabs button{border:0;border-radius:0;border-bottom:3px solid transparent;background:transparent;color:inherit;padding:9px 15px}
.book .tabs [aria-pressed=true]{background:transparent;color:var(--mockup-accent,#6521d0);border-bottom-color:currentColor}
.dark .book .tabs [aria-pressed=true]{color:#c7a8ff}
.book .book-exports [data-csv]{background:#590ce4;color:white;border-color:#590ce4}
.book .book-exports [data-csv]:hover{background:#4810b5}
.book .book-kpis{margin:4px 0}
.book .book-kpis>div{padding:5px 10px}
.book .book-kpis strong{font-size:15px}
.book .book-group-bar{margin-top:0}
.book .bar{padding:4px 0}
.book .bar details>div{min-width:min(240px,80vw)}
@media(max-width:600px){.book .tabs{flex-wrap:nowrap;overflow-x:auto}.book .tabs button{white-space:nowrap;flex:none}}
/* Keep the worksheet primary; secondary tools remain available. */
.book .book-heading{border-bottom:1px solid var(--line);padding:10px 0 14px}
.book .book-heading h2{font-size:clamp(22px,2.4vw,30px)}
.book .bar{gap:6px}
.book .bar[data-filters]{padding:0}
.book .bar input[type=search]{min-width:130px;flex:0 1 190px}
.book .viewport{height:clamp(300px,70vh,1100px)}
.book .book-more>div{left:auto;right:0;width:min(320px,80vw)}
.book .book-more>div>*{margin-bottom:5px}
.book .book-totals>div{position:static;width:auto;max-height:none;box-shadow:none;padding:0;border:0}
.book .book-totals>summary{cursor:pointer;color:var(--report-muted)}
.book .tabs button svg{display:none}
.book .tabs button{border-inline-end:1px solid var(--line)}
.book .gridline.group.depth-1,.book .gridline.group.depth-2,.book .gridline.group.depth-3{background:var(--sheet-band)}
.book .gridline .sheet-indent{display:inline-block;height:19px;vertical-align:middle;background:repeating-linear-gradient(to right,transparent 0,transparent 7px,var(--line) 7px,var(--line) 8px,transparent 8px,transparent 16px)}
.book .gridline .sheet-indent:not([style="width: 0px;"]){border-bottom:1px solid var(--line)}
@media(max-width:600px){.book .book-more>div{left:0;right:auto}.book .bar input[type=search]{flex:1 1 100%}}
/* Frozen row index and first data column, matching the worksheet reference. */
.book .gridline>.sheet-gutter{width:42px;flex:0 0 42px;position:sticky;left:0;z-index:3;text-align:center;background:var(--bg);color:var(--report-muted,#625975);font-size:12px;font-weight:400;padding:7px 3px}
.book .gridline.head>.sheet-gutter{padding-top:26px}
.book .gridline>:nth-child(2){position:sticky;left:42px;z-index:2;background:inherit}
.book .gridline.head>:nth-child(2){text-align:left}
.book .gridline.head>.sheet-gutter{background:var(--bg)}
.book .gridline.head small{font-weight:400}
.book .gridline .sheet-indent{height:18px}
.book .gridline .sheet-indent[style="width: 0px;"]{display:none}
.book .gridline.group button{margin-right:8px}
.book .gridline.foot{border-top:1px solid var(--line)}
.book .gridline.head,.book .gridline.foot{z-index:5}
@media(max-width:600px){.book .gridline>:nth-child(2){position:relative;left:auto;z-index:1}}
/* Compact date scope popover. */
.book .book-date>summary{white-space:nowrap;cursor:pointer}
.book .book-date>div{min-width:250px;display:grid;gap:8px;padding:12px}
.book .book-date:not([open])>div{display:none}
.book .book-date input,.book .book-date select{width:100%;box-sizing:border-box}
.book .book-date>div button{justify-content:center}
.book .book-date>summary::before{content:'Date range: ';font-weight:600}
/* Final worksheet surface and filter menu alignment. */
.book .gridline.head>*{font-size:13px;font-weight:700}
.book .gridline.head small{display:block;height:19px;font-size:11px;font-weight:400}
.book .gridline.head>.sheet-gutter{font-size:12px;font-weight:400}
.book .gridline>*{box-sizing:border-box}
.book .gridline.group>.sheet-gutter,.book .gridline.foot>.sheet-gutter{background:var(--bg)}
.book .gridline.group.depth-0{font-weight:700}
.book .gridline.group.depth-1,.book .gridline.group.depth-2,.book .gridline.group.depth-3{font-weight:600}
.book .bar details>summary{list-style:none;display:flex;align-items:center;gap:12px;min-height:34px;box-sizing:border-box}
.book .bar details>summary::-webkit-details-marker{display:none}
.book .bar details>summary::after{content:'';width:7px;height:7px;border-right:1.5px solid currentColor;border-bottom:1.5px solid currentColor;transform:rotate(45deg);margin-left:auto;margin-top:-4px}
.book .bar details[open]>summary{border-color:var(--sheet-purple)}
.book .bar details>div{border-radius:8px;max-height:min(380px,65vh);padding:10px}
.book [data-filters] details>div>input[type=search]{width:100%;min-width:0;margin-bottom:6px}
.book [data-filters] details section{max-height:190px;overflow:auto}
.book [data-filters] details label{padding:7px 4px;cursor:pointer}
.book [data-filters] details label:hover{background:var(--sheet-band)}
.book [data-filters] input[type=checkbox]{accent-color:#6521d0;width:16px;height:16px;padding:0}
.book .sheet-filter-actions{display:flex;flex-wrap:wrap;gap:5px;border-top:1px solid var(--line);padding-top:8px;margin-top:6px}
.book .sheet-filter-actions button:last-child{margin-left:auto;background:#590ce4;color:white;border-color:#590ce4}
.book .tabs{padding:0;gap:0;border-bottom:1px solid var(--line)}
.book .tabs button{background:transparent;border-top:0;border-radius:0;padding:12px 18px;font-size:14px}
.book .tabs [aria-pressed=true]{background:transparent;border-bottom:3px solid currentColor}
.book [data-note]{padding:4px 0;font-size:11px}
.book .book-exports [data-csv]{color:white}
@media(max-width:600px){.book .bar details>summary{min-height:44px}.book .tabs button{padding:10px 12px}.book .book-exports{width:100%}.book .book-exports :is(button,a){min-height:40px}}
/* Accounting workspace navigation and visible filter choices. */
.book .tabs{margin:0 0 12px;gap:4px;flex-wrap:wrap}
.book .tabs button{border:1px solid var(--line);border-radius:7px;padding:9px 15px;background:var(--bg)}
.book .tabs button svg{display:block}
.book .tabs [aria-pressed=true]{background:var(--sheet-purple);color:white;border-color:var(--sheet-purple)}
.book [data-filters] details section{min-height:0;max-height:240px}
.book [data-filters] details label{white-space:normal;overflow-wrap:anywhere}
.book .sheet-filter-empty{padding:10px 4px;color:var(--report-muted,#625975)}
.book [data-empty]{padding:22px;border:1px solid var(--line);background:var(--bg);border-radius:8px;margin:8px 0;color:var(--report-muted,#625975)}
.book [data-empty][hidden]{display:none}
.book .viewport.is-empty{height:auto;min-height:0}
.book .bar{row-gap:8px}
.book .book-heading p{font-size:13px}
body:has(main.accounting-portal .book) main.accounting-portal{max-width:none;width:100%;padding-inline:clamp(12px,2vw,32px);grid-template-columns:minmax(0,1fr)}
.accounting-portal .book .tabs{position:sticky;top:0;z-index:16;background:var(--report-panel,#fff);padding:8px 0}
.book .bar[data-filters]{flex-wrap:wrap}
.book .bar details>div{min-width:min(280px,80vw)}
.book .bar details label input{flex-shrink:0}
/* Compact accounting report modes. Keep grid row height aligned with virtual scrolling. */
.book .book-heading{padding:4px 0 8px;gap:8px}
.book .book-heading h2{font-size:22px}
.book .book-heading p{font-size:12px}
.book .tabs{margin-bottom:5px}
.book .tabs button{padding:6px 12px;font-size:13px}
.book .book-kpis{margin:5px 0 8px;grid-template-columns:repeat(auto-fit,minmax(125px,1fr))}
.book .book-kpis>div{padding:7px 12px;min-height:48px;box-sizing:border-box}
.book .book-kpis span{font-size:11px}
.book .book-kpis strong{font-size:17px;line-height:1.3}
.book .book-modes{display:flex;gap:0;align-items:center;margin-left:auto}
.book .book-modes button{padding:6px 10px;border:1px solid var(--line);background:var(--bg);color:inherit;font-size:12px;font-weight:650}
.book .book-modes button:first-child{border-radius:6px 0 0 6px}
.book .book-modes button:last-child{border-radius:0 6px 6px 0;border-left:0}
.book .book-modes button[aria-pressed=true]{background:var(--sheet-purple);color:white}
.book .viewport{height:clamp(280px,calc(100dvh - 320px),1200px)}
.book .viewport.is-empty{height:auto}
.book .gridline.head,.book .gridline.foot{background:#30204e;color:#fff}
.book .gridline.head small{color:var(--report-muted,#625975)}
.book .gridline.head>.sheet-gutter,.book .gridline.foot>.sheet-gutter{background:#30204e;color:#fff}
.book .gridline.foot .negative{color:#ffb4b4}
.book[data-view=dashboard] .viewport{display:none}
.book .book-dashboard{margin:8px 0;border:1px solid var(--line);border-radius:8px;background:var(--bg);padding:14px;min-width:0}
.book .book-dashboard[hidden]{display:none}
.book .book-dashboard h3{margin:0;font-size:16px;font-weight:700;text-transform:capitalize}
.book .dashboard-note{font-size:12px;color:var(--report-muted,#625975);margin:4px 0 12px}
.book .dashboard-table{overflow:auto}
.book .dashboard-table table{width:100%;border-collapse:collapse;font-variant-numeric:tabular-nums;font-size:13px}
.book .dashboard-table :is(th,td){padding:9px 12px;border-bottom:1px solid var(--line);white-space:nowrap;text-align:right}
.book .dashboard-table th:first-child{text-align:left}
.book .dashboard-table thead,.book .dashboard-table tfoot{background:var(--sheet-band);font-weight:700}
.book .dashboard-table button{background:transparent;color:inherit;border:0;text-align:left;font-weight:650;cursor:pointer;text-decoration:underline;text-underline-offset:3px}
.book .dashboard-table tbody tr:hover{background:var(--sheet-band)}
@media(max-width:600px){.book .book-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.book .book-modes{margin-left:0}.book .book-kpis strong{font-size:15px}}
/* Final compact report layout: one metric strip, dense worksheet, optional visuals. */
.book .book-heading{padding:4px 0 7px;border-bottom:0}
.book .book-heading h2{font-size:21px;line-height:1.2}
.book .book-heading p{margin:2px 0 0}
.book .book-exports{align-items:center}
.book .book-exports :is(button,a,summary){font-size:12px;padding:6px 9px}
.book .book-export-menu>summary{cursor:pointer;list-style:none;border:1px solid var(--line);border-radius:6px;font-weight:650}
.book .book-export-menu>div{left:auto;right:0;min-width:215px;display:grid;gap:6px}
.book .book-export-menu:not([open])>div{display:none}
.book .book-export-menu :is(button,a){width:100%;text-align:left}
.book .book-kpis{background:var(--bg);border-radius:7px;margin:6px 0}
.book .book-kpis>div{padding:6px 12px;min-height:49px}
.book .book-kpis strong{font-size:17px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.book .book-kpis span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-size:11px}
.book .bar :is(button,input,select,summary,a){font-size:12px;padding:5px 8px;min-height:32px;box-sizing:border-box}
.book .bar{gap:5px;padding:3px 0}
.book .bar input[type=search]{flex:1 1 155px;max-width:230px}
.book .book-modes{margin-left:0}
.book .tabs{align-items:center;margin-bottom:4px}
.book .tabs .book-modes{margin-left:auto}
.book .gridline.head{height:50px}
.book .gridline.group.depth-0{background:var(--sheet-band);font-weight:750}
.book .gridline.group.depth-1,.book .gridline.group.depth-2,.book .gridline.group.depth-3{background:color-mix(in srgb,var(--bg) 55%,var(--sheet-band))}
.book .gridline:not(.group):not(.head):not(.foot):nth-child(even){background:color-mix(in srgb,var(--bg) 93%,var(--sheet-band))}
.book .gridline.head small{background:var(--bg);color:var(--report-muted,#625975)}
.book .gridline.foot .positive{color:#bbf7d0}
.book .viewport{height:clamp(280px,calc(100dvh - 300px),1200px)}
.book .viewport.is-empty{height:auto}
.book .dashboard-visuals{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(0,1fr);gap:10px;margin-bottom:14px}
.book .dashboard-chart{border:1px solid var(--line);border-radius:7px;padding:12px;min-width:0}
.book .dashboard-chart h4{font-size:13px;font-weight:700;margin:0 0 8px}
.book .dashboard-bar-row{margin:6px 0}
.book .dashboard-bar-label,.book .dashboard-total-line{display:flex;justify-content:space-between;align-items:center;gap:8px;font-size:12px}
.book .dashboard-bar-label span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.book .dashboard-bar-label strong,.book .dashboard-total-line strong{white-space:nowrap;font-variant-numeric:tabular-nums}
.book .dashboard-track{height:6px;border-radius:4px;background:var(--sheet-band);margin-top:4px;overflow:hidden}
.book .dashboard-fill{height:100%;border-radius:4px;background:#7834cf}
.book .dashboard-fill.loss{background:#b91c1c}
.book .dashboard-total-line{padding:7px 0;border-bottom:1px solid var(--line)}
.book .dashboard-total-line:last-child{border-bottom:0}
.book .dashboard-table :is(td,th){padding:7px 10px}
.book .dashboard-table thead,.book .dashboard-table tfoot{background:#30204e;color:#fff}
.book [data-view-mode]:focus-visible,.book .dashboard-table button:focus-visible{outline:2px solid #9a6de0;outline-offset:2px}
@media(max-width:700px){.book .dashboard-visuals{grid-template-columns:1fr}.book .tabs .book-modes{margin-left:0}.book .bar :is(button,input,select,summary,a){min-height:44px}.book .book-kpis strong{font-size:15px}.book .book-kpis>div{min-width:0}.book .book-heading h2{font-size:19px}}
</style>
<section class="book" wire:ignore data-vx-no-pagination data-tab="{{ $report }}" data-pref="{{ auth()->id() }}"
    data-url="{{ route('accounting.workbook',['sheet'=>'sales']) }}" data-today="{{ now('America/Chicago')->toDateString() }}"
    data-group="{{ $filters['group']??'' }}">
    <div class="book-heading">
        <div><h2>Accounting reports <span aria-hidden="true">/</span> <span data-report-heading>{{ ucfirst($report) }}</span></h2><p>Review financial records and export reports for the selected business and period.</p></div>
        <div class="book-exports"><details class="book-export-menu"><summary>Export reports</summary><div>
            <button type="button" data-csv><x-filament::icon icon="heroicon-o-arrow-down-tray" class="h-4 w-4 shrink-0" aria-hidden="true" /> Download CSV</button>
            <button type="button" data-summary><x-filament::icon icon="heroicon-o-document-text" class="h-4 w-4 shrink-0" aria-hidden="true" /> Summary CSV</button>
            <a data-book href="{{ route('accounting.workbook',['sheet'=>'xlsx']+$scope) }}"><x-filament::icon icon="heroicon-o-table-cells" class="h-4 w-4 shrink-0" aria-hidden="true" /> Export workbook .xlsx</a>
        </div></details></div>
    </div>
    <div class="tabs">
        @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loans','expenses'=>'Expenses'] as $id=>$name)
            <button data-sheet="{{ $id }}"><x-filament::icon :icon="(['sales'=>'heroicon-o-chart-bar','payroll'=>'heroicon-o-banknotes','loans'=>'heroicon-o-credit-card','expenses'=>'heroicon-o-receipt-percent','profit'=>'heroicon-o-arrow-trending-up'])[$id]" class="h-4 w-4 shrink-0" aria-hidden="true" /> {{ $name }}</button>
        @endforeach
        <div class="book-modes" role="group" aria-label="Report view">
            <button type="button" data-view-mode="dashboard" aria-pressed="false">Dashboard</button>
            <button type="button" data-view-mode="sheet" aria-pressed="true">Spreadsheet</button>
        </div>
    </div>
    <div class="book-kpis" data-kpis aria-label="Filtered financial totals" hidden></div>
    <form class="bar">
        <select name="business" aria-label="Business">@foreach($businesses as $id=>$name)<option value="{{ $id }}" @selected($businessId==$id)>{{ $name }}</option>@endforeach</select>
        <details class="book-date"><summary><span data-date-label>{{ $filters['from'] }} – {{ $filters['until'] }}</span></summary><div>
        <select aria-label="Date range" data-period><option>Custom</option>@foreach(['Today','Yesterday','This week','Last week','This month','Last month','This quarter','This year','Last year','All time'] as $period)<option>{{ $period }}</option>@endforeach</select>
        <input required aria-label="From" type="date" name="from" value="{{ $filters['from'] }}">
        <input required aria-label="Through" type="date" name="until" value="{{ $filters['until'] }}">
        <button class="primary"><x-filament::icon icon="heroicon-o-check" class="h-4 w-4 shrink-0" aria-hidden="true" /> Apply</button>
        </div></details>

        <a data-classic href="{{ request()->fullUrlWithQuery(['classic'=>1]) }}"><x-filament::icon icon="heroicon-o-document-chart-bar" class="h-4 w-4 shrink-0" aria-hidden="true" /> Original reports / PDF</a>
        @if(auth()->user()->isOwner() && !auth()->user()->isAccounting())
        <a data-editor href="{{ route('filament.admin.pages.accounting-reports', ['report'=>'profit','expense_month'=>substr($filters['until'],0,7)]+$scope) }}"><x-filament::icon icon="heroicon-o-cog-6-tooth" class="h-4 w-4 shrink-0" aria-hidden="true" /> Manage expenses</a>
        @endif
    </form>
    
    <div class="bar">
        <input type="search" aria-label="Search worksheet" placeholder="Search records…" data-find>
        <span class="bar" data-filters></span>
        <select aria-label="Group by" data-grouping></select>
        <button data-expand><x-filament::icon icon="heroicon-o-chevron-double-down" class="h-4 w-4 shrink-0" aria-hidden="true" /> Expand all</button><button data-collapse><x-filament::icon icon="heroicon-o-chevron-double-up" class="h-4 w-4 shrink-0" aria-hidden="true" /> Collapse all</button>
        <button type="button" data-reset>Reset filters &amp; layout</button>
        <details class="book-more"><summary>More options</summary><div>
        <select aria-label="Expand to level" data-level></select>
        <button data-full><x-filament::icon icon="heroicon-o-arrows-pointing-out" class="h-4 w-4 shrink-0" aria-hidden="true" /> Full screen</button>
        <div class="book-group-bar"><strong>Quick groups</strong><div class="book-quick-groups" data-quick-groups></div></div>
        </div></details>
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
<script src="{{ asset('js/accounting-grid.js') }}?v=11" defer></script>
