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
