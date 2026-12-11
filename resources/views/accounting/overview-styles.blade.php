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
