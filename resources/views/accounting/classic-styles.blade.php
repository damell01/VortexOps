/* Original reports, profit overview and expense editor: same tokens and shapes
   as the workbook (accounting/workbook-styles) so the two views read as one. */
.fi-page .vxr.vx-accounting{
    --mockup-accent:var(--vxw-accent,#7c3aed);--mockup-line:var(--vxw-border,#e5e5ec);
    --mockup-tint:color-mix(in oklab,var(--vxw-accent,#7c3aed) 7%,var(--vxw-surface,#fff));
    --report-tint:color-mix(in oklab,var(--vxw-accent,#7c3aed) 7%,var(--vxw-surface,#fff));
    gap:14px
}
.fi-page .vxr.vx-accounting .accounting-mockup-header{gap:10px 16px}
.fi-page .vxr.vx-accounting .accounting-mockup-header>h2{font-size:clamp(18px,2vw,22px);font-weight:750;letter-spacing:-.02em}
.fi-page .vxr.vx-accounting .accounting-mockup-controls{gap:8px}
.fi-page .vxr.vx-accounting .accounting-mockup-controls :is(select,summary,a,button),
.fi-page .vxr.vx-accounting :is(.accounting-mockup-panel-heading,.accounting-workbook-exports) :is(input,select,a){
    min-height:36px;padding:0 12px;border:1px solid var(--vxw-border);border-radius:var(--vxw-radius-sm,10px);
    background-color:var(--vxw-surface);color:inherit;font-size:13px;font-weight:600;box-sizing:border-box
}
.fi-page .vxr.vx-accounting .accounting-mockup-controls select{padding-right:36px}
.fi-page .vxr.vx-accounting .accounting-mockup-controls :is(summary,a,button):hover{border-color:var(--vxw-border-strong)}
.fi-page .vxr.vx-accounting .accounting-mockup-controls :is(button[type=submit],.accounting-mockup-primary),
.fi-page .vxr.vx-accounting .accounting-workbook-exports .accounting-workbook-download{background:var(--vxw-accent);border-color:var(--vxw-accent);color:#fff}
.fi-page .vxr.vx-accounting .accounting-mockup-popover{border-color:var(--vxw-border);border-radius:var(--vxw-radius-sm,10px);background:var(--vxw-surface);box-shadow:var(--vxw-shadow-pop)}

/* Tabs: one pill group, the current report filled. */
.fi-page .vxr.vx-accounting :is(.accounting-mockup-tabs,.report-switch){display:flex;width:fit-content;max-width:100%;overflow-x:auto;gap:4px;padding:4px;border:1px solid var(--vxw-border);border-radius:12px;background:var(--vxw-surface)}
.fi-page .vxr.vx-accounting :is(.accounting-mockup-tabs,.report-switch) a{min-height:36px;padding:0 14px;border:0;border-radius:9px;background:transparent;color:var(--vxw-muted);font-size:13.5px;font-weight:600;white-space:nowrap;display:inline-flex;align-items:center;gap:6px;text-decoration:none}
.fi-page .vxr.vx-accounting :is(.accounting-mockup-tabs,.report-switch) a:hover{background:var(--vxw-sunken);color:var(--vxw-text)}
.fi-page .vxr.vx-accounting :is(.accounting-mockup-tabs,.report-switch) a[aria-current=page]{background:var(--vxw-accent);color:#fff;border:0}

/* KPI cards: separate cards with an icon tile, as in the workbook. */
.fi-page .vxr.vx-accounting :is(.accounting-mockup-kpis,.accounting-kpi-grid){gap:12px;border:0;border-radius:0;overflow:visible;background:transparent}
.fi-page .vxr.vx-accounting .accounting-mockup-kpis>div,.fi-page .vxr.vx-accounting .accounting-kpi-grid>.accounting-metric{
    padding:14px 16px;border:1px solid var(--vxw-border);border-radius:var(--vxw-radius,14px);background:var(--vxw-surface);box-shadow:var(--vxw-shadow)}
.fi-page .vxr.vx-accounting .accounting-mockup-kpis>div>svg{width:40px;height:40px;padding:9px;box-sizing:border-box;border-radius:11px;background:var(--mockup-tint);color:var(--vxw-accent)}
.fi-page .vxr.vx-accounting .accounting-mockup-kpis>div>span{font-size:12.5px;font-weight:600;color:var(--vxw-muted)}
.fi-page .vxr.vx-accounting .accounting-mockup-kpis strong{color:var(--vxw-text);font-size:clamp(18px,1.6vw,22px);margin-top:2px}
.fi-page .vxr.vx-accounting .accounting-metric-icon{width:40px;height:40px;flex-basis:40px;border-radius:11px;background:var(--mockup-tint);color:var(--vxw-accent)}

/* Panels and tables. */
.fi-page .vxr.vx-accounting :is(.accounting-mockup-panel,.workbook-panel,.chart-panel,.accounting-summary-card){padding:14px 16px;border:1px solid var(--vxw-border);border-radius:var(--vxw-radius,14px);background:var(--vxw-surface);box-shadow:var(--vxw-shadow)}
.fi-page .vxr.vx-accounting .report-icon{border-radius:10px;background:var(--mockup-tint);color:var(--vxw-accent)}
.fi-page .vxr.vx-accounting :is(.table,.accounting-sheet-scroll,.accounting-mockup-scroll){border-color:var(--vxw-border);border-radius:var(--vxw-radius-sm,10px)}
.fi-page .vxr.vx-accounting :is(.table,.accounting-mockup-table,.accounting-sheet) thead th{background:color-mix(in oklab,var(--vxw-accent) 6%,var(--vxw-surface));color:var(--vxw-muted);font-size:12px;font-weight:700}
.fi-page .vxr.vx-accounting .table tbody tr.subtotal>*,.fi-page .vxr.vx-accounting .accounting-sheet tfoot :is(th,td),.fi-page .vxr.vx-accounting .accounting-sheet-subtotal>*{
    background:color-mix(in oklab,var(--vxw-accent) 14%,var(--vxw-surface));font-weight:750}
.fi-page .vxr.vx-accounting .report-status{border-radius:99px;padding:2px 9px;background:var(--vxw-warn-soft);color:var(--vxw-warn)}
.fi-page .vxr.vx-accounting .report-status.complete{background:var(--vxw-ok-soft);color:var(--vxw-ok)}
.fi-page .vxr.vx-accounting :is(.accounting-mockup-raw,.accounting-report-notes)>summary{color:var(--vxw-accent-ink);font-weight:650;cursor:pointer}
.fi-page .vxr.vx-accounting :is(.expense-edit-link,.quick-filters a){border:1px solid var(--vxw-border);border-radius:var(--vxw-radius-sm,10px);background:var(--vxw-surface);color:var(--vxw-accent-ink);text-decoration:none;font-weight:600}
.fi-page .vxr.vx-accounting .expense-mode button[aria-pressed=true],.fi-page .vxr.vx-accounting .business-switch a[aria-current=true]{background:var(--vxw-accent);border-color:var(--vxw-accent)}
@media(max-width:700px){
    .fi-page .vxr.vx-accounting .accounting-mockup-controls :is(select,summary,a,button){min-height:44px}
    .fi-page .vxr.vx-accounting :is(.accounting-mockup-tabs,.report-switch){width:100%}
}
