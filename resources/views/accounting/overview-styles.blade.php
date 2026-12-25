/* Shared report-specific presentation; no global navigation changes. */
.accounting-activity-overview{display:grid;gap:12px;margin:6px 0 12px;min-width:0}
.accounting-kpi-grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:10px}
.accounting-metric,.accounting-summary-card{min-width:0;background:var(--report-panel,#fff);border:1px solid var(--report-border,#ded8ed);border-radius:10px;padding:12px;color:inherit}
.accounting-metric{display:flex;align-items:flex-start;gap:9px}
.accounting-metric-icon{display:grid;place-items:center;flex:0 0 32px;width:32px;height:32px;background:var(--report-tint,#f5f0fc);color:#8253c8;border-radius:8px}
.accounting-metric-icon svg{width:20px;height:20px}
.accounting-metric>div{min-width:0}
.accounting-metric small,.accounting-metric span:not(.accounting-metric-icon){display:block;font-size:11px;color:var(--report-muted,#625975);line-height:1.35}
.accounting-metric strong{display:block;font-size:clamp(15px,1.25vw,22px);font-weight:750;line-height:1.4;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.accounting-overview-grid{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(0,1fr);gap:12px}
.accounting-summary-card h3{font-size:15px;font-weight:650;margin:0 0 10px}
.accounting-summary-card .table{max-height:210px}
.accounting-breakdown-row{display:flex;justify-content:space-between;align-items:center;gap:8px;margin:6px 0;font-size:13px}
.accounting-breakdown-track{height:7px;background:var(--report-tint,#f5f0fc);border-radius:20px;overflow:hidden}
.accounting-breakdown-track i{display:block;height:100%;background:#8551c5;border-radius:20px}
.accounting-detail-heading{display:flex;justify-content:space-between;align-items:center;gap:8px;margin:8px 0}
.accounting-detail-heading h2{margin:0;font-size:16px}
.accounting-detail-heading span{background:var(--report-tint,#f5f0fc);color:var(--report-muted,#625975);padding:4px 9px;border-radius:20px;font-size:12px}
@media(max-width:1300px){.accounting-kpi-grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:700px){.accounting-kpi-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.accounting-overview-grid{grid-template-columns:1fr}}
@media print{.accounting-summary-card .table{max-height:none;overflow:visible}.accounting-summary-card{break-inside:avoid}}

/* Workbook mode: preserve the familiar grid while avoiding fixed-height nested scrolling. */
.accounting-workbook-summary{display:grid;grid-template-columns:minmax(0,1fr);gap:12px;min-width:0}
.accounting-workbook-summary .workbook-panel,.accounting-workbook-months .workbook-panel{min-width:0;padding:10px 12px}
.accounting-workbook-summary .workbook-table,.accounting-workbook-months .workbook-table{max-height:none!important;overflow-x:auto!important;overflow-y:hidden!important}
.accounting-workbook-summary .workbook-table table,.accounting-workbook-months .workbook-table table{border-collapse:separate;border-spacing:0;width:100%;font-variant-numeric:tabular-nums}
.accounting-workbook-summary .workbook-table thead,.accounting-workbook-months .workbook-table thead{display:table-header-group!important;position:static!important}
.accounting-workbook-summary .workbook-table thead th,.accounting-workbook-months .workbook-table thead th{position:static!important;background:var(--report-tint,#eee8f8);color:inherit;white-space:normal;line-height:1.2;font-size:12px}
.accounting-workbook-summary .workbook-table th,.accounting-workbook-summary .workbook-table td,.accounting-workbook-months .workbook-table th,.accounting-workbook-months .workbook-table td{border-bottom:1px solid var(--report-border,#ded8ed);border-inline-end:1px solid var(--report-border,#ded8ed);padding:6px 9px}
.accounting-workbook-summary .workbook-table tbody th,.accounting-workbook-months .workbook-table tbody th{white-space:nowrap;text-align:left;background:var(--report-panel,#fff)}
.accounting-workbook-summary .workbook-table tbody td,.accounting-workbook-months .workbook-table tbody td{text-align:right;white-space:nowrap}
.accounting-workbook-summary .workbook-table tr.subtotal>*,.accounting-workbook-months .workbook-table tr.subtotal>*{background:var(--report-tint,#eee8f8)!important;font-weight:750;border-top:2px solid #9272bb}
.accounting-workbook-months{display:grid;gap:12px;min-width:0}
.workbook-month-index{display:flex;flex-wrap:wrap;gap:6px}
.workbook-month-index a{border:1px solid var(--report-border,#ded8ed);padding:5px 10px;border-radius:5px;font-size:12px;text-decoration:none}
.workbook-month-title{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:8px}
.workbook-month-title h3{font-size:16px;font-weight:700;margin:0}
.workbook-month-title span{font-size:12px;color:var(--report-muted,#625975)}
.workbook-month-title a{margin-left:auto;font-size:12px}
.workbook-month-sheet{scroll-margin-top:130px}
@media(min-width:1900px){.accounting-workbook-summary{grid-template-columns:minmax(0,1.15fr) minmax(0,1fr)}}
@media print{.accounting-workbook-summary{display:block}.workbook-month-index,.workbook-month-title a{display:none!important}.accounting-workbook-summary .workbook-table,.accounting-workbook-months .workbook-table{overflow:visible!important}.workbook-month-title{break-after:avoid}}

/* Monthly workbook: streams on the left, monthly paid and expenses alongside. */
.workbook-month-grid{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);align-items:start;gap:10px}
.workbook-month-financials{display:grid;gap:10px;min-width:0}
.workbook-expense-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;align-items:start}
.workbook-month-grid .workbook-table{min-width:0;border:1px solid var(--report-border,#ded8ed);border-radius:4px}
.workbook-month-grid .workbook-table th,.workbook-month-grid .workbook-table td{font-size:12px;padding:5px 7px}
.workbook-month-financials .workbook-table tbody th{white-space:normal;overflow-wrap:anywhere}
.workbook-cell-note{font-size:11px;line-height:1.35;margin:5px 7px;color:var(--report-muted,#625975)}
.workbook-month-title{background:var(--report-tint,#eee8f8);border-bottom:1px solid var(--report-border,#ded8ed);padding:8px 10px;margin-bottom:8px}
@media(min-width:1450px){.accounting-workbook-summary{grid-template-columns:minmax(0,1.1fr) minmax(0,1fr);align-items:start}}
@media(max-width:1450px){.workbook-month-grid{grid-template-columns:minmax(0,1fr)}.workbook-month-financials{grid-template-columns:minmax(0,1fr) minmax(0,1.4fr);align-items:start}.workbook-month-financials>.workbook-cell-note{grid-column:1/-1}}
@media(max-width:850px){.workbook-month-financials,.workbook-expense-grid{grid-template-columns:minmax(0,1fr)}}
@media print{.workbook-month-grid,.workbook-month-financials{display:block}.workbook-expense-grid{display:grid;grid-template-columns:1fr 1fr}.workbook-month-grid .workbook-table{margin-bottom:8px}}

/* Accounting worksheets use normal table flow, never generic floating headers. */
:is(.vx-accounting,.accounting-portal) .table{max-height:none!important;height:auto!important;overflow-x:auto!important;overflow-y:hidden!important;min-width:0;max-width:100%;margin-bottom:0}
:is(.vx-accounting,.accounting-portal) .table table{display:table!important;width:100%!important;border-collapse:separate;border-spacing:0;table-layout:auto}
:is(.vx-accounting,.accounting-portal) .table thead{display:table-header-group!important;position:static!important;inset:auto!important;transform:none!important}
:is(.vx-accounting,.accounting-portal) .table tbody{display:table-row-group!important}
:is(.vx-accounting,.accounting-portal) .table tr{display:table-row!important;position:static!important;inset:auto!important;transform:none!important}
:is(.vx-accounting,.accounting-portal) .table thead th{display:table-cell!important;position:static!important;inset:auto!important;top:auto!important;bottom:auto!important;transform:none!important;box-shadow:none!important;background:var(--report-tint,#eee8f8);color:inherit;white-space:normal;line-height:1.3;font-weight:650;font-size:12px;padding:9px 10px;vertical-align:middle}
.vxr.vx-accounting .workbook-panel .workbook-table thead th:first-child{position:static!important;inset:auto!important}
:is(.vx-accounting,.accounting-portal) .table tbody td,:is(.vx-accounting,.accounting-portal) .table tbody th{display:table-cell!important;padding:7px 10px;font-size:13px;border-bottom:1px solid var(--report-border,#e3ddeb);vertical-align:middle}
:is(.vx-accounting,.accounting-portal) .table tbody tr:nth-child(even){background:color-mix(in srgb,var(--report-panel,#fff) 96%,#6941b5)}
:is(.vx-accounting,.accounting-portal) .table .amount{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
:is(.vx-accounting,.accounting-portal) .vx-mobile-pages{display:none!important}
:is(.vx-accounting,.accounting-portal) tbody tr.vx-mobile-page-hidden{display:table-row!important}
:is(.vx-accounting,.accounting-portal) .workbook-month-grid{display:grid;grid-template-columns:minmax(0,1fr);gap:14px}
:is(.vx-accounting,.accounting-portal) .workbook-month-financials{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.4fr);gap:12px;align-items:start}
:is(.vx-accounting,.accounting-portal) .workbook-month-financials>.workbook-cell-note{grid-column:1/-1}
:is(.vx-accounting,.accounting-portal) .workbook-month-sheet .workbook-table{width:100%;max-width:100%}
:is(.vx-accounting,.accounting-portal) .accounting-results-panel{padding:14px;background:var(--report-panel,#fff)}
:is(.vx-accounting,.accounting-portal) .accounting-results-panel .accounting-detail-heading{margin:0 0 12px}
:is(.vx-accounting,.accounting-portal) .accounting-results-table td:not(.amount){white-space:normal;overflow-wrap:anywhere;min-width:74px}
:is(.vx-accounting,.accounting-portal) .accounting-results-table th{min-width:72px}
:is(.vx-accounting,.accounting-portal) .accounting-status-pill{display:inline-block;font-size:12px;line-height:1.35;padding:3px 8px;border-radius:20px;background:var(--report-tint,#eee8f8);font-weight:550;white-space:normal}
:is(.vx-accounting,.accounting-portal) .workbook-month-title{padding:10px 12px;margin-bottom:12px}
@media(max-width:1100px){:is(.vx-accounting,.accounting-portal) .workbook-month-financials{grid-template-columns:minmax(0,1fr)}}
@media print{:is(.vx-accounting,.accounting-portal) .table{overflow:visible!important;contain:none!important}:is(.vx-accounting,.accounting-portal) .workbook-month-financials{display:block}}

.vx-accounting .accounting-profit-layout{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr);gap:12px;align-items:start}
.vx-accounting .accounting-profit-layout .accounting-breakdown-row{padding:7px 4px;margin:0;border-bottom:1px solid var(--report-border)}
.vx-accounting .accounting-profit-layout .accounting-profit-total{background:var(--report-tint);font-weight:750;border-radius:5px;padding:10px}
.vx-accounting .accounting-profit-layout .subtotal>*{background:var(--report-tint);font-weight:750}
.vx-accounting .accounting-profit-layout strong{font-variant-numeric:tabular-nums}
@media(max-width:1050px){.vx-accounting .accounting-profit-layout{grid-template-columns:minmax(0,1fr)}}
@media print{.vx-accounting .accounting-profit-layout{display:block}}
