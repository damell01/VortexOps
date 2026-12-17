{{-- Accounting workbook look. Colours come from the shared --vxw-* tokens so
     light and dark follow the panel theme. Everything is scoped to .vxa-book. --}}
<style>
.fi-page:has(.vxa-book) .fi-header{display:none}
.vx-accounting .vxa-book{
    --a-line:var(--vxw-border,#e5e5ec);--a-line-strong:var(--vxw-border-strong,#d2d2dc);
    --a-bg:var(--vxw-surface,#fff);--a-bg2:var(--vxw-surface-2,#f9f9fb);--a-sunken:var(--vxw-sunken,#f2f2f6);
    --a-text:var(--vxw-text,#15151c);--a-muted:var(--vxw-muted,#5c5c6b);--a-faint:var(--vxw-faint,#8a8a99);
    --a-accent:var(--vxw-accent,#7c3aed);--a-accent-ink:var(--vxw-accent-ink,#6d28d9);
    --a-soft:color-mix(in oklab,var(--a-accent) 9%,var(--a-bg));--a-band:color-mix(in oklab,var(--a-accent) 6%,var(--a-bg));
    --a-total:color-mix(in oklab,var(--a-accent) 15%,var(--a-bg));
    --a-ok:var(--vxw-ok,#047857);--a-bad:var(--vxw-bad,#be123c);--a-warn:var(--vxw-warn,#b45309);
    --a-radius:var(--vxw-radius,14px);--a-radius-sm:var(--vxw-radius-sm,10px);--a-shadow:var(--vxw-shadow,0 1px 2px rgb(18 18 28 / .05));
    --a-row:36px;
    position:relative;display:grid;gap:14px;min-width:0;max-width:100%;contain:inline-size;
    color:var(--a-text);font-size:14px;line-height:1.4;background:transparent;padding:0;border:0
}
.vxa-book:fullscreen{padding:16px;overflow:auto;background:var(--vxw-page,#f6f6f9)}
.vx-accounting .vxa-book :is(h1,h2,h3,h4,p){margin:0}
.vx-accounting .vxa-book a{text-decoration:none;color:inherit}
.vx-accounting .vxa-book label{display:flex;gap:6px;align-items:center}
.vx-accounting .vxa-book [hidden]{display:none!important}
.vx-accounting .vxa-book svg{width:16px;height:16px;flex:none}

/* Shared control look: outline buttons, selects, summaries. */
.vx-accounting .vxa-book :is(button,select,input,summary,.book-exports a,[data-editor]){
    display:inline-flex;align-items:center;gap:6px;min-height:36px;box-sizing:border-box;padding:0 12px;
    border:1px solid var(--a-line);border-radius:var(--a-radius-sm);background-color:var(--a-bg);color:inherit;
    font:inherit;font-size:13px;font-weight:600;cursor:pointer;box-shadow:none;transition:border-color .15s,background-color .15s,color .15s
}
.vx-accounting .vxa-book :is(input[type=date],input[type=search],select){font-weight:500;cursor:auto}
.vx-accounting .vxa-book select{cursor:pointer;padding-right:36px}
.vx-accounting .vxa-book :is(button,summary,.book-exports a,[data-editor]):hover{border-color:var(--a-line-strong);background:var(--a-bg2)}
.vx-accounting .vxa-book :is(button,a,input,select,summary,[tabindex]):focus-visible{outline:2px solid var(--a-accent);outline-offset:2px}
.vx-accounting .vxa-book :is(button.primary,.book-exports a.is-primary){background:var(--a-accent);border-color:var(--a-accent);color:#fff}
.vx-accounting .vxa-book :is(button.primary,.book-exports a.is-primary):hover{background:var(--a-accent-ink);border-color:var(--a-accent-ink)}
.vx-accounting .vxa-book button:disabled{opacity:.5;cursor:not-allowed}
.vx-accounting .vxa-book details{position:relative}
.vx-accounting .vxa-book details>summary{list-style:none}
.vx-accounting .vxa-book details>summary::-webkit-details-marker{display:none}
.vx-accounting .vxa-book details>summary::after{content:'';width:6px;height:6px;margin:-3px 0 0 4px;border-right:1.5px solid currentColor;border-bottom:1.5px solid currentColor;transform:rotate(45deg);opacity:.6}
.vx-accounting .vxa-book details[open]>summary{border-color:var(--a-accent)}
.vx-accounting .vxa-book .bar details>div{position:absolute;z-index:20;top:calc(100% + 6px);left:0;min-width:min(260px,80vw);max-height:min(400px,65vh);overflow:auto;padding:10px;
    background:var(--a-bg);border:1px solid var(--a-line);border-radius:var(--a-radius-sm);box-shadow:var(--vxw-shadow-pop,0 16px 40px -12px rgb(18 18 28 / .22))}
.vx-accounting .vxa-book .bar details:not([open])>div{display:none}

/* Heading: icon tile, title, export actions. */
.vx-accounting .vxa-book .book-heading{display:flex;align-items:center;justify-content:space-between;gap:12px 20px;flex-wrap:wrap}
.vx-accounting .vxa-book .vxa-title{display:flex;align-items:center;gap:14px;min-width:0}
.vx-accounting .vxa-book .vxa-title-icon{display:grid;place-items:center;width:48px;height:48px;border-radius:12px;flex:none;background:var(--a-soft);color:var(--a-accent)}
.vx-accounting .vxa-book .vxa-title-icon svg{width:26px;height:26px}
.vx-accounting .vxa-book h1{font-size:clamp(20px,2.2vw,26px);line-height:1.2;font-weight:750;letter-spacing:-.02em}
.vx-accounting .vxa-book .vxa-crumb{color:var(--a-faint);font-weight:400;margin:0 2px}
.vx-accounting .vxa-book [data-report-heading]{color:var(--a-accent-ink)}
.vx-accounting .vxa-book .book-heading p{margin-top:3px;color:var(--a-muted);font-size:13px}
.vx-accounting .vxa-book .book-heading p strong{color:var(--a-text);font-weight:650}
.vx-accounting .vxa-book .book-exports{display:flex;gap:8px;flex-wrap:wrap}

/* Tabs and the dashboard/spreadsheet switch. */
.vx-accounting .vxa-book .tabs{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.vx-accounting .vxa-book .vxa-tablist{display:flex;gap:4px;padding:4px;border:1px solid var(--a-line);border-radius:12px;background:var(--a-bg);max-width:100%;overflow-x:auto;scrollbar-width:none}
.vx-accounting .vxa-book .vxa-tablist button{border:0;background:transparent;min-height:38px;padding:0 16px;border-radius:9px;white-space:nowrap;color:var(--a-muted);font-size:14px}
.vx-accounting .vxa-book .vxa-tablist button:hover{background:var(--a-sunken);color:var(--a-text)}
.vx-accounting .vxa-book .vxa-tablist button[aria-pressed=true]{background:var(--a-accent);color:#fff;box-shadow:0 6px 16px -10px var(--a-accent)}
.vx-accounting .vxa-book .book-modes{display:inline-flex;padding:3px;border:1px solid var(--a-line);border-radius:10px;background:var(--a-bg)}
.vx-accounting .vxa-book .book-modes button{border:0;background:transparent;min-height:32px;border-radius:7px;color:var(--a-muted)}
.vx-accounting .vxa-book .book-modes button[aria-pressed=true]{background:var(--a-soft);color:var(--a-accent-ink)}

/* Filter card. */
.vx-accounting .vxa-book .vxa-filters{display:flex;align-items:flex-end;gap:10px 14px;flex-wrap:wrap;padding:12px 14px;border:1px solid var(--a-line);border-radius:var(--a-radius);background:var(--a-bg);box-shadow:var(--a-shadow)}
.vx-accounting .vxa-book .vxa-field{display:grid;gap:4px;min-width:min(100%,180px)}
.vx-accounting .vxa-book .vxa-field>span{font-size:12px;font-weight:600;color:var(--a-muted)}
.vx-accounting .vxa-book .vxa-field select{width:100%;min-width:200px}
.vx-accounting .vxa-book .book-date>summary{min-width:230px;white-space:nowrap}
.vx-accounting .vxa-book .bar .book-date>div{display:grid;gap:8px;min-width:250px;padding:12px}
.vx-accounting .vxa-book .book-date>div :is(select,input,button){width:100%;justify-content:center}
.vx-accounting .vxa-book .vxa-filters-end{margin-left:auto}

/* KPI cards with change against the prior period. */
.vx-accounting .vxa-book .book-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:12px}
.vx-accounting .vxa-book .vxa-kpi{display:flex;align-items:flex-start;gap:12px;min-width:0;padding:14px 16px;border:1px solid var(--a-line);border-radius:var(--a-radius);background:var(--a-bg);box-shadow:var(--a-shadow)}
.vx-accounting .vxa-book .vxa-kpi-icon{display:grid;place-items:center;width:40px;height:40px;border-radius:11px;flex:none;background:var(--a-soft);color:var(--a-accent)}
.vx-accounting .vxa-book .vxa-kpi-icon svg{width:22px;height:22px}
.vx-accounting .vxa-book .vxa-kpi-body{display:grid;gap:2px;min-width:0}
.vx-accounting .vxa-book .vxa-kpi-label{font-size:12.5px;font-weight:600;color:var(--a-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.vx-accounting .vxa-book .vxa-kpi-value{font-size:clamp(18px,1.7vw,23px);font-weight:750;letter-spacing:-.02em;font-variant-numeric:tabular-nums;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.vx-accounting .vxa-book .vxa-kpi.is-negative .vxa-kpi-value{color:var(--a-bad)}
.vx-accounting .vxa-book .vxa-kpi:first-child{background:linear-gradient(135deg,var(--a-accent),var(--a-accent-ink));border-color:transparent;color:#fff}
.vx-accounting .vxa-book .vxa-kpi:first-child :is(.vxa-kpi-label,.vxa-delta-row>span){color:rgb(255 255 255 / .82)}
.vx-accounting .vxa-book .vxa-kpi:first-child .vxa-kpi-value{color:#fff}
.vx-accounting .vxa-book .vxa-kpi:first-child .vxa-kpi-icon{background:rgb(255 255 255 / .16);color:#fff}
.vx-accounting .vxa-book .vxa-kpi:first-child .vxa-delta{background:rgb(255 255 255 / .92);color:#52525e}
.vx-accounting .vxa-book .vxa-kpi:first-child .vxa-delta.is-up{color:#047857}
.vx-accounting .vxa-book .vxa-kpi:first-child .vxa-delta.is-down{color:#be123c}
.vx-accounting .vxa-book .vxa-delta-row{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:3px;font-size:12px;color:var(--a-faint)}
.vx-accounting .vxa-book .vxa-delta{display:inline-flex;align-items:center;padding:1px 7px;border-radius:99px;font-size:11.5px;font-weight:750;background:var(--a-sunken);color:var(--a-muted);font-variant-numeric:tabular-nums}
.vx-accounting .vxa-book .vxa-delta.is-up{background:var(--vxw-ok-soft,#ecfdf5);color:var(--a-ok)}
.vx-accounting .vxa-book .vxa-delta.is-down{background:var(--vxw-bad-soft,#fff1f2);color:var(--a-bad)}

/* Worksheet toolbar. */
.vx-accounting .vxa-book .vxa-toolbar{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.vx-accounting .vxa-book .vxa-search{position:relative;flex:1 1 220px;max-width:320px}
.vx-accounting .vxa-book .vxa-search svg{position:absolute;left:11px;color:var(--a-faint);pointer-events:none}
.vx-accounting .vxa-book .vxa-search input{width:100%;padding-left:34px}
.vx-accounting .vxa-book [data-filters]{display:contents}
.vx-accounting .vxa-book [data-filters] details label{display:flex;gap:8px;padding:7px 6px;border-radius:7px;cursor:pointer;white-space:normal;overflow-wrap:anywhere}
.vx-accounting .vxa-book [data-filters] details label:hover{background:var(--a-band)}
.vx-accounting .vxa-book [data-filters] details section{max-height:240px;overflow:auto}
.vx-accounting .vxa-book [data-filters] details>div>input[type=search]{width:100%;margin-bottom:6px}
.vx-accounting .vxa-book [data-filters] input[type=checkbox]{min-height:0;width:16px;height:16px;padding:0;accent-color:var(--a-accent);flex:none}
.vx-accounting .vxa-book .sheet-filter-actions{display:flex;flex-wrap:wrap;gap:6px;border-top:1px solid var(--a-line);padding-top:8px;margin-top:6px}
.vx-accounting .vxa-book .sheet-filter-actions button:last-child{margin-left:auto;background:var(--a-accent);border-color:var(--a-accent);color:#fff}
.vx-accounting .vxa-book .sheet-filter-empty{padding:10px 4px;color:var(--a-muted)}
.vx-accounting .vxa-book .book-group-bar{display:flex;align-items:center;gap:8px}
.vx-accounting .vxa-book .book-group-bar>span{font-size:13px;font-weight:650;color:var(--a-muted);white-space:nowrap}
.vx-accounting .vxa-book .book-quick-groups{display:inline-flex;border:1px solid var(--a-line);border-radius:var(--a-radius-sm);overflow:hidden;background:var(--a-bg)}
.vx-accounting .vxa-book .book-quick-groups button{border:0;border-radius:0;border-inline-start:1px solid var(--a-line);min-height:34px;padding:0 12px;text-transform:capitalize}
.vx-accounting .vxa-book .book-quick-groups button:first-child{border-inline-start:0}
.vx-accounting .vxa-book .book-quick-groups button[aria-pressed=true]{background:var(--a-accent);color:#fff}
.vx-accounting .vxa-book [data-grouping]{max-width:240px}
.vx-accounting .vxa-book .vxa-toolbar-end{display:flex;gap:8px;flex-wrap:wrap;margin-left:auto}
.vx-accounting .vxa-book .bar .book-more>div{left:auto;right:0;display:grid;gap:8px;min-width:220px}
.vx-accounting .vxa-book .book-more>div :is(select,button){width:100%}
.vx-accounting .vxa-book [data-note]{font-size:12px;color:var(--a-muted);margin-top:-6px}
.vx-accounting .vxa-book [data-empty]{padding:28px;text-align:center;border:1px dashed var(--a-line-strong);border-radius:var(--a-radius);background:var(--a-bg);color:var(--a-muted)}
.vx-accounting .vxa-book output{display:block;font-size:12.5px;color:var(--a-muted);margin-top:-6px}

/* Worksheet grid. Row height must match ROW in public/js/accounting-grid.js. */
.vx-accounting .vxa-book .viewport{position:relative;height:clamp(300px,calc(100dvh - 300px),1200px);overflow:auto;overflow-anchor:none;user-select:none;
    border:1px solid var(--a-line);border-radius:var(--a-radius);background:var(--a-bg);box-shadow:var(--a-shadow);scrollbar-width:thin}
.vx-accounting .vxa-book .viewport.is-empty{height:auto}
.vx-accounting .vxa-book[data-view=dashboard] .viewport{display:none}
.vx-accounting .vxa-book .gridline{display:flex;width:max-content;min-width:100%;height:var(--a-row);background:var(--a-bg)}
.vx-accounting .vxa-book .gridline>*{display:block;flex:none;position:relative;box-sizing:border-box;padding:0 12px;line-height:calc(var(--a-row) - 1px);
    border-bottom:1px solid var(--a-line);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-variant-numeric:tabular-nums;font-size:13px}
.vx-accounting .vxa-book .gridline>.sheet-gutter{display:none}
.vx-accounting .vxa-book .gridline>:nth-child(2){position:sticky;left:0;z-index:2;background:inherit;box-shadow:1px 0 0 var(--a-line)}
.vx-accounting .vxa-book .gridline.head,.vx-accounting .vxa-book .gridline.foot{position:sticky;z-index:5}
.vx-accounting .vxa-book .gridline.head{top:0;height:44px;background:var(--a-band);cursor:pointer}
.vx-accounting .vxa-book .gridline.head>*{display:flex;align-items:center;line-height:1.15;white-space:normal;font-size:12px;font-weight:700;color:var(--a-muted);border-bottom-color:var(--a-line-strong)}
.vx-accounting .vxa-book .gridline.head>[style*="right"]{justify-content:flex-end;text-align:right}
.vx-accounting .vxa-book .gridline.head small{display:none}
.vx-accounting .vxa-book .gridline.head>*:hover{color:var(--a-text)}
.vx-accounting .vxa-book .gridline i{position:absolute;right:0;top:0;width:7px;height:100%;cursor:col-resize}
.vx-accounting .vxa-book .gridline.head i:hover{background:var(--a-accent-line,var(--a-soft))}
.vx-accounting .vxa-book .gridline.foot{bottom:0;background:var(--a-total);font-weight:750}
.vx-accounting .vxa-book .gridline.foot>*{border-top:2px solid color-mix(in oklab,var(--a-accent) 45%,transparent);border-bottom:0;font-size:13.5px}
.vx-accounting .vxa-book .gridline:not(.head):not(.foot):not(.group):nth-child(even){background:var(--a-bg2)}
.vx-accounting .vxa-book .gridline.group.depth-0{background:var(--a-band);font-weight:700}
.vx-accounting .vxa-book .gridline.group.depth-1,.vx-accounting .vxa-book .gridline.group.depth-2,.vx-accounting .vxa-book .gridline.group.depth-3{background:color-mix(in oklab,var(--a-accent) 3%,var(--a-bg));font-weight:600}
.vx-accounting .vxa-book .gridline:not(.head):not(.foot):hover{background:var(--a-soft)}
.vx-accounting .vxa-book .gridline .selected{box-shadow:inset 0 0 0 2px var(--a-accent);background:var(--a-soft)}
.vx-accounting .vxa-book .gridline .negative{color:var(--a-bad)}
.vx-accounting .vxa-book .gridline .positive{color:var(--a-ok);font-weight:700}
.vx-accounting .vxa-book .gridline .sheet-indent{display:inline-block;height:1px;vertical-align:middle}
.vx-accounting .vxa-book .gridline button{display:inline-grid;place-items:center;min-height:0;width:22px;height:22px;padding:0;margin-right:6px;vertical-align:middle;
    border:0;border-radius:6px;background:transparent;color:var(--a-muted);font-size:0}
.vx-accounting .vxa-book .gridline button::before{content:'';width:6px;height:6px;border-right:1.75px solid currentColor;border-bottom:1.75px solid currentColor;transform:rotate(-45deg);transition:transform .15s}
.vx-accounting .vxa-book .gridline button[aria-expanded=true]::before{transform:rotate(45deg);margin-top:-3px}
.vx-accounting .vxa-book .gridline button:hover{background:var(--a-soft);color:var(--a-accent-ink)}
.vx-accounting .vxa-book .book-avatar,.vx-accounting .vxa-book .book-channel-mark{display:inline-grid;place-items:center;width:24px;height:24px;margin-right:8px;vertical-align:middle;border-radius:50%;
    background:var(--a-soft);color:var(--a-accent-ink);font-size:10px;font-weight:750;line-height:1}
.vx-accounting .vxa-book .book-channel-mark{border-radius:7px;font-size:11px}

/* Dashboard mode. */
.vx-accounting .vxa-book .book-dashboard{display:grid;gap:14px;min-width:0}
.vx-accounting .vxa-book .dashboard-visuals{display:grid;gap:12px;grid-template-columns:minmax(0,1.5fr) minmax(0,1fr) minmax(0,1fr)}
.vx-accounting .vxa-book .dashboard-visuals[data-count="2"]{grid-template-columns:minmax(0,1.4fr) minmax(0,1fr)}
.vx-accounting .vxa-book .dashboard-visuals[data-count="1"]{grid-template-columns:minmax(0,1fr)}
.vx-accounting .vxa-book :is(.vxa-panel,.dashboard-chart){min-width:0;padding:14px 16px;border:1px solid var(--a-line);border-radius:var(--a-radius);background:var(--a-bg);box-shadow:var(--a-shadow)}
.vx-accounting .vxa-book :is(.vxa-panel,.dashboard-chart)>h4{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:10px;font-size:14.5px;font-weight:700}
.vx-accounting .vxa-book .vxa-legend{display:flex;gap:12px;flex-wrap:wrap;font-size:12px;font-weight:500;color:var(--a-muted)}
.vx-accounting .vxa-book .vxa-legend span{display:inline-flex;align-items:center;gap:5px}
.vx-accounting .vxa-book .vxa-legend i{width:9px;height:9px;border-radius:50%}
.vx-accounting .vxa-book .vxa-trend{display:block;width:100%;height:auto}
.vx-accounting .vxa-book .vxa-grid{stroke:var(--a-line);stroke-width:1}
.vx-accounting .vxa-book .vxa-grid.is-zero{stroke:var(--a-line-strong)}
.vx-accounting .vxa-book .vxa-axis{fill:var(--a-faint);font-size:11px}
.vx-accounting .vxa-book .vxa-area{fill:color-mix(in oklab,var(--a-accent) 12%,transparent)}
.vx-accounting .vxa-book .vxa-line{fill:none;stroke-width:2.25;stroke-linejoin:round;stroke-linecap:round}
.vx-accounting .vxa-book :is(.vxa-line.s0){stroke:var(--a-accent)}
.vx-accounting .vxa-book :is(.vxa-line.s1){stroke:color-mix(in oklab,var(--a-accent) 45%,#c4b5fd)}
.vx-accounting .vxa-book :is(.vxa-line.s2){stroke:#16a34a}
.vx-accounting .vxa-book .vxa-dot{stroke:var(--a-bg);stroke-width:1.5}
.vx-accounting .vxa-book :is(.vxa-dot.s0,.vxa-legend i.s0){fill:var(--a-accent);background:var(--a-accent)}
.vx-accounting .vxa-book :is(.vxa-dot.s1,.vxa-legend i.s1){fill:color-mix(in oklab,var(--a-accent) 45%,#c4b5fd);background:color-mix(in oklab,var(--a-accent) 45%,#c4b5fd)}
.vx-accounting .vxa-book :is(.vxa-dot.s2,.vxa-legend i.s2){fill:#16a34a;background:#16a34a}
.vx-accounting .vxa-book .vxa-share{display:flex;align-items:center;gap:16px;flex-wrap:wrap}
.vx-accounting .vxa-book .vxa-donut-wrap{position:relative;width:150px;height:150px;flex:none;margin:auto}
.vx-accounting .vxa-book .vxa-donut{width:100%;height:100%}
.vx-accounting .vxa-book .vxa-donut-track{fill:none;stroke:var(--a-sunken);stroke-width:16}
.vx-accounting .vxa-book .vxa-donut-seg{fill:none;stroke-width:16}
.vx-accounting .vxa-book .vxa-donut-center{position:absolute;inset:0;display:grid;place-content:center;text-align:center}
.vx-accounting .vxa-book .vxa-donut-center strong{font-size:18px;font-weight:750;font-variant-numeric:tabular-nums}
.vx-accounting .vxa-book .vxa-donut-center span{font-size:11px;color:var(--a-muted)}
.vx-accounting .vxa-book .vxa-share-list{flex:1 1 170px;min-width:0;list-style:none;margin:0;padding:0;display:grid;gap:7px}
.vx-accounting .vxa-book .vxa-share-list li{display:grid;grid-template-columns:10px minmax(0,1fr) auto auto;align-items:center;gap:8px;font-size:12.5px}
.vx-accounting .vxa-book .vxa-share-list i{width:10px;height:10px;border-radius:50%}
.vx-accounting .vxa-book .vxa-share-list span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vx-accounting .vxa-book .vxa-share-list em{font-style:normal;color:var(--a-faint);font-variant-numeric:tabular-nums}
.vx-accounting .vxa-book .vxa-share-list strong{font-variant-numeric:tabular-nums}
.vx-accounting .vxa-book .c0{stroke:var(--a-accent);background:var(--a-accent)}
.vx-accounting .vxa-book .c1{stroke:#a78bfa;background:#a78bfa}
.vx-accounting .vxa-book .c2{stroke:#06b6d4;background:#06b6d4}
.vx-accounting .vxa-book .c3{stroke:#5eead4;background:#5eead4}
.vx-accounting .vxa-book .c4{stroke:#f59e0b;background:#f59e0b}
.vx-accounting .vxa-book .c5{stroke:var(--a-faint);background:var(--a-faint)}
.vx-accounting .vxa-book .dashboard-bar-row{margin:9px 0}
.vx-accounting .vxa-book .dashboard-bar-label{display:flex;justify-content:space-between;align-items:center;gap:8px;font-size:12.5px}
.vx-accounting .vxa-book .dashboard-bar-label span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--a-muted)}
.vx-accounting .vxa-book .dashboard-bar-label strong{white-space:nowrap;font-variant-numeric:tabular-nums}
.vx-accounting .vxa-book .dashboard-track{height:7px;margin-top:4px;border-radius:99px;background:var(--a-sunken);overflow:hidden}
.vx-accounting .vxa-book .dashboard-fill{height:100%;border-radius:99px;background:linear-gradient(90deg,var(--a-accent),color-mix(in oklab,var(--a-accent) 55%,#c4b5fd))}
.vx-accounting .vxa-book .dashboard-fill.gain{background:#16a34a}
.vx-accounting .vxa-book .dashboard-fill.loss{background:var(--a-bad)}
.vx-accounting .vxa-book .dashboard-heading{display:flex;align-items:baseline;gap:6px 12px;flex-wrap:wrap}
.vx-accounting .vxa-book .dashboard-heading h3{font-size:16px;font-weight:700;text-transform:capitalize}
.vx-accounting .vxa-book .dashboard-note{font-size:12px;color:var(--a-muted)}
.vx-accounting .vxa-book .dashboard-table{overflow:auto;border:1px solid var(--a-line);border-radius:var(--a-radius);background:var(--a-bg);box-shadow:var(--a-shadow)}
.vx-accounting .vxa-book .dashboard-table table{width:100%;border-collapse:collapse;font-variant-numeric:tabular-nums;font-size:13px}
.vx-accounting .vxa-book .dashboard-table :is(th,td){padding:10px 14px;border-bottom:1px solid var(--a-line);white-space:nowrap;text-align:right;background:transparent;color:inherit}
.vx-accounting .vxa-book .dashboard-table :is(th:first-child){text-align:left}
.vx-accounting .vxa-book .dashboard-table thead th{position:static;background:var(--a-band);color:var(--a-muted);font-size:12px;font-weight:700;text-transform:capitalize}
.vx-accounting .vxa-book .dashboard-table tfoot :is(th,td){background:var(--a-total);font-weight:750;border-bottom:0;border-top:2px solid color-mix(in oklab,var(--a-accent) 45%,transparent)}
.vx-accounting .vxa-book .dashboard-table tbody tr:hover{background:var(--a-band)}
.vx-accounting .vxa-book .dashboard-table td.negative{color:var(--a-bad)}
.vx-accounting .vxa-book .dashboard-table td.positive{color:var(--a-ok);font-weight:700}
.vx-accounting .vxa-book .dashboard-table tbody th button{min-height:0;padding:0;border:0;background:transparent;font-weight:650;color:var(--a-text)}
.vx-accounting .vxa-book .dashboard-table tbody th button:hover{color:var(--a-accent-ink);background:transparent}

/* Payroll: pay-run progress and one card per person. */
.vx-accounting .vxa-book .vxa-panel--runs{display:grid;gap:10px}
.vx-accounting .vxa-book .vxa-panel--runs>h4{margin:0}
.vx-accounting .vxa-book .vxa-run{display:grid;grid-template-columns:minmax(150px,auto) minmax(0,1fr);align-items:center;gap:8px 16px}
.vx-accounting .vxa-book .vxa-run-label{font-size:12.5px;font-weight:600;color:var(--a-muted);font-variant-numeric:tabular-nums}
.vx-accounting .vxa-book .vxa-steps{display:flex;list-style:none;margin:0;padding:0}
.vx-accounting .vxa-book .vxa-steps li{flex:1;display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:var(--a-faint);white-space:nowrap}
.vx-accounting .vxa-book .vxa-steps li::before{content:'';width:18px;height:18px;flex:none;border-radius:50%;border:2px solid var(--a-line-strong);box-sizing:border-box;background:var(--a-bg)}
.vx-accounting .vxa-book .vxa-steps li:not(:last-child)::after{content:'';flex:1;height:2px;min-width:16px;margin-right:8px;background:var(--a-line)}
.vx-accounting .vxa-book .vxa-steps li.is-done{color:var(--a-text)}
.vx-accounting .vxa-book .vxa-steps li.is-done::before{border-color:var(--a-ok);background:var(--a-ok) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='M4 8.5l2.5 2.5L12 5.5' fill='none' stroke='white' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") center/12px no-repeat}
.vx-accounting .vxa-book .vxa-steps li.is-done:not(:last-child)::after{background:var(--a-ok)}
.vx-accounting .vxa-book .vxa-people{display:grid;gap:10px}
.vx-accounting .vxa-book .vxa-person{border:1px solid var(--a-line);border-radius:var(--a-radius);background:var(--a-bg);box-shadow:var(--a-shadow);overflow:hidden}
.vx-accounting .vxa-book .vxa-person>summary{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;width:100%;min-height:58px;padding:10px 16px;border:0;border-radius:0;background:transparent}
.vx-accounting .vxa-book .vxa-person>summary::after{margin-left:0}
.vx-accounting .vxa-book .vxa-person[open]>summary{background:var(--a-band);border-bottom:1px solid var(--a-line)}
.vx-accounting .vxa-book .vxa-person-who{display:flex;align-items:center;gap:8px;flex-wrap:wrap;min-width:0}
.vx-accounting .vxa-book .vxa-person-who strong{font-size:15px}
.vx-accounting .vxa-book .vxa-person-who .book-avatar{width:36px;height:36px;font-size:13px}
.vx-accounting .vxa-book .vxa-chip{display:inline-flex;align-items:center;height:22px;padding:0 9px;border-radius:99px;font-size:11.5px;font-weight:650;text-transform:capitalize;background:var(--vxw-info-soft,#f0f9ff);color:var(--vxw-info,#0369a1);border:1px solid var(--vxw-info-line,#bae6fd)}
.vx-accounting .vxa-book .vxa-chip.is-bad{background:var(--vxw-bad-soft,#fff1f2);color:var(--a-bad);border-color:var(--vxw-bad-line,#fecdd3);text-transform:none}
.vx-accounting .vxa-book .vxa-chip.is-warn{background:var(--vxw-warn-soft,#fffbeb);color:var(--a-warn);border-color:var(--vxw-warn-line,#fcd9a0);text-transform:none}
.vx-accounting .vxa-book .vxa-person-pay{display:grid;justify-items:end;margin-left:auto}
.vx-accounting .vxa-book .vxa-person-pay small{font-size:11.5px;color:var(--a-muted);font-weight:600}
.vx-accounting .vxa-book .vxa-person-pay strong{font-size:20px;font-weight:750;color:var(--a-accent-ink);font-variant-numeric:tabular-nums}
.vx-accounting .vxa-book .vxa-person-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px;padding:12px 16px}
.vx-accounting .vxa-book .vxa-person-grid>div{display:grid;gap:2px;padding:9px 12px;border:1px solid var(--a-line);border-radius:var(--a-radius-sm)}
.vx-accounting .vxa-book .vxa-person-grid span{font-size:12px;color:var(--a-muted)}
.vx-accounting .vxa-book .vxa-person-grid strong{font-size:15px;font-variant-numeric:tabular-nums}
.vx-accounting .vxa-book .vxa-person-grid>.is-bad{background:var(--vxw-bad-soft,#fff1f2);border-color:var(--vxw-bad-line,#fecdd3)}
.vx-accounting .vxa-book .vxa-person-grid>.is-bad strong{color:var(--a-bad)}
.vx-accounting .vxa-book button.vxa-link{margin:0 16px 12px;min-height:0;padding:0;border:0;background:transparent;color:var(--a-accent-ink)}
.vx-accounting .vxa-book button.vxa-link:hover{background:transparent;text-decoration:underline;text-underline-offset:3px}

@media(max-width:1100px){.vx-accounting .vxa-book .dashboard-visuals,.vx-accounting .vxa-book .dashboard-visuals[data-count]{grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr))}}
@media(max-width:700px){
    .vx-accounting .vxa-book :is(button,select,input,summary,.book-exports a,[data-editor]){min-height:44px}
    .vx-accounting .vxa-book .vxa-tablist button,.vx-accounting .vxa-book .book-quick-groups button{min-height:40px}
    .vx-accounting .vxa-book .book-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}
    .vx-accounting .vxa-book .vxa-kpi{flex-direction:column;gap:8px;padding:12px}
    .vx-accounting .vxa-book .vxa-field,.vx-accounting .vxa-book .vxa-field select,.vx-accounting .vxa-book .book-date>summary{width:100%;min-width:0}
    .vx-accounting .vxa-book .vxa-filters-end,.vx-accounting .vxa-book .vxa-toolbar-end{margin-left:0}
    .vx-accounting .vxa-book .vxa-search{max-width:none;flex-basis:100%}
    .vx-accounting .vxa-book .book-group-bar{flex-wrap:wrap;max-width:100%;overflow-x:auto}
    .vx-accounting .vxa-book .gridline>:nth-child(2){position:relative;left:auto;z-index:1}
    .vx-accounting .vxa-book .vxa-run{grid-template-columns:1fr}
    .vx-accounting .vxa-book .vxa-steps li{font-size:11.5px}
}
@media print{
    .vx-accounting .vxa-book :is(.book-exports,.tabs,.vxa-filters,.vxa-toolbar,[data-note]){display:none!important}
    .vx-accounting .vxa-book .viewport{height:auto;overflow:visible;box-shadow:none}
    .vx-accounting .vxa-book .vxa-kpi,.vx-accounting .vxa-book .vxa-panel{break-inside:avoid;box-shadow:none}
}
</style>
