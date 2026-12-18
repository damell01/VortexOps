<x-filament-panels::page>
<style>
.vx-accounting .filters,.vx-accounting nav{display:flex;flex-wrap:wrap;gap:1rem;align-items:end}.vx-accounting label{display:grid;gap:.35rem}.vx-accounting input,.vx-accounting select,.vx-accounting button{border:1px solid #9ca3af;border-radius:.5rem;padding:.5rem .75rem}.vx-accounting button{background:#6941b5;color:white;cursor:pointer}.vx-accounting button.secondary{background:transparent;color:inherit}.vx-accounting a{text-decoration:underline}.vx-accounting h1{font-size:1.5rem;font-weight:700}.vx-accounting h2{font-size:1.25rem;font-weight:600;margin:1rem 0}.vx-accounting .table{overflow:auto;border:1px solid #9ca3af55;border-radius:.75rem}.vx-accounting table{width:100%;border-collapse:collapse}.vx-accounting th,.vx-accounting td{padding:.75rem;text-align:left;border-bottom:1px solid #9ca3af33}.vx-accounting .amount{text-align:right;font-variant-numeric:tabular-nums}.vx-accounting .subtotal,.vx-accounting thead{background:#9ca3af15}.vx-accounting .kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:1rem}.vx-accounting .kpi,.vx-accounting .chart-panel{border:1px solid #9ca3af55;border-radius:.75rem;padding:1rem;margin-bottom:1rem}.vx-accounting .kpi strong{display:block;font-size:1.5rem}.vx-accounting .chart-row{display:grid;grid-template-columns:5rem minmax(0,1fr) 8rem;gap:.5rem;align-items:center;margin:.5rem 0}.vx-accounting .track{display:flex;height:1rem;background:#9ca3af33;border-radius:.25rem;overflow:hidden}.vx-accounting .track span{display:block}.vx-accounting .chart-value{text-align:right}.vx-accounting .report-switch{margin:1rem 0}.vx-accounting .report-switch [aria-current=page]{font-weight:bold}.vx-accounting p{margin:.75rem 0}
.vx-accounting .accounting-tabs,.vx-accounting .report-switch{display:flex;align-items:center;gap:.35rem;padding:.3rem;border:1px solid #9ca3af44;border-radius:.75rem;width:fit-content;max-width:100%;margin-bottom:1.25rem}.vx-accounting .accounting-tabs a,.vx-accounting .report-switch a{padding:.55rem .9rem;border-radius:.5rem;text-decoration:none;font-size:.875rem;font-weight:600}.vx-accounting a[aria-current=page]{background:#6941b5;color:white}.vx-accounting .filters{padding:1rem;border:1px solid #9ca3af44;border-radius:.75rem;margin:1.25rem 0}.vx-accounting .filters label{font-size:.875rem;font-weight:600}.vx-accounting .table{max-height:34rem;margin-bottom:1.5rem}.vx-accounting thead th{position:sticky;top:0;background:#f3f4f6;z-index:1;font-size:.78rem;white-space:nowrap}.dark .vx-accounting thead th{background:#27272a}.vx-accounting td,.vx-accounting tbody th{font-size:.875rem;white-space:nowrap}.vx-accounting tbody tr:nth-child(even){background:#9ca3af0c}.vx-accounting tbody tr.subtotal{background:#6941b51c;font-weight:700}.vx-accounting .report-status{display:inline-block;padding:.25rem .6rem;border-radius:999px;background:#d977061c;color:#92400e;font-size:.75rem;font-weight:600}.dark .vx-accounting .report-status{color:#fbbf24}.vx-accounting .report-status.complete{background:#16a34a1c;color:#166534}.dark .vx-accounting .report-status.complete{color:#86efac}.vx-accounting .report-note{font-size:.875rem;color:inherit;opacity:.8}.vx-accounting .kpi{padding:1.25rem;border-top:3px solid #6941b5}.vx-accounting .chart-panel{padding:1.25rem}.vx-accounting .chart-panel h3{font-weight:600;margin-bottom:.75rem}.vx-accounting .chart-row{font-size:.875rem}.vx-accounting .chart-value{font-variant-numeric:tabular-nums}

.vx-accounting{width:100%;min-width:0;font-size:.875rem;--report-border:#ded8ed;--report-panel:#fff;--report-muted:#625975;--report-tint:#f5f0fc}.dark .vx-accounting{--report-border:#423951;--report-panel:#211b2c;--report-muted:#c6bbd8;--report-tint:#30243f}.vx-accounting .kpis{grid-template-columns:repeat(5,minmax(0,1fr));gap:.8rem;margin:0 0 1rem}.vx-accounting .kpi{display:flex;align-items:flex-start;gap:.7rem;min-width:0;padding:1rem;border:1px solid var(--report-border);border-radius:1rem;background:var(--report-panel);box-shadow:0 2px 6px #30134a0a;margin:0}.vx-accounting .kpi-green{background:#edf9f1;border-color:#cfead8}.dark .vx-accounting .kpi-green{background:#173326;border-color:#28533b}.vx-accounting .kpi-green strong{color:#16803c}.dark .vx-accounting .kpi-green strong{color:#86efac}.vx-accounting .kpi strong{font-size:clamp(1rem,1.35vw,1.5rem);line-height:1.35;overflow-wrap:anywhere;letter-spacing:-.025em}.vx-accounting .kpi-label{display:block;font-size:.75rem;font-weight:650}.vx-accounting small{font-size:.73rem;color:var(--report-muted)}.vx-accounting .report-icon{flex:0 0 2.5rem;width:2.5rem;height:2.5rem;display:grid;place-items:center;background:#ede1fc;color:#7024ba;border-radius:.75rem}.dark .vx-accounting .report-icon{background:#432961;color:#dec2ff}.vx-accounting .report-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:1rem}.vx-accounting .chart-panel,.vx-accounting .workbook-panel{min-width:0;border:1px solid var(--report-border);border-radius:1rem;padding:1rem;background:var(--report-panel);box-shadow:0 2px 6px #30134a0a;margin:0 0 1rem}.vx-accounting .panel-heading{display:flex;align-items:center;gap:.7rem;margin-bottom:1rem}.vx-accounting .panel-heading h3,.vx-accounting .panel-heading h2{font-size:1.05rem;line-height:1.3;margin:0;font-weight:700}.vx-accounting .expense-total{margin-left:auto;background:var(--report-tint);border-radius:.7rem;padding:.5rem .75rem;text-align:right}.vx-accounting .expense-total strong{display:block}.vx-accounting .expense-line{display:grid;grid-template-columns:minmax(8rem,1fr) minmax(3rem,2fr) minmax(5rem,auto);align-items:center;gap:.7rem;padding:.6rem 0;border-bottom:1px solid var(--report-border)}.vx-accounting .expense-line strong{text-align:right;font-size:.8rem}.vx-accounting .track{height:.65rem;background:#d9ccea66}.vx-accounting .track span{background:linear-gradient(90deg,#7932be,#a36ce2);border-radius:1rem}.vx-accounting .empty-note{padding:.75rem;background:var(--report-tint);border-radius:.6rem;font-size:.8rem;color:var(--report-muted)}.vx-accounting .table{width:100%;max-width:100%;margin:0}.vx-accounting .table table{width:100%!important;min-width:100%;table-layout:auto}.vx-accounting thead th{background:#42206b;color:#fff;padding:.65rem .65rem;font-size:.72rem}.dark .vx-accounting thead th{background:#42206b}.vx-accounting tbody th,.vx-accounting tbody td{padding:.65rem;font-size:.8rem}.vx-accounting tbody tr.subtotal{background:var(--report-tint)}.vx-accounting .filters{background:var(--report-panel);gap:.65rem;padding:.8rem;margin:.75rem 0}.vx-accounting .filters input,.vx-accounting .filters select,.vx-accounting .filters button{font-size:.8rem}.vx-accounting .report-switch,.vx-accounting .accounting-tabs{margin:.5rem 0 .85rem}.vx-accounting .workbook-grid{display:grid;grid-template-columns:minmax(0,1fr);gap:1rem}.vx-accounting .workbook-panel .report-note{margin:.2rem 0 1rem;font-size:.75rem}.vx-accounting .workbook-panel .table{max-height:30rem}.vx-accounting .workbook-panel .panel-heading{margin-bottom:.5rem}.vx-accounting .report-title{font-size:1.35rem;margin:0}.vx-accounting .report-intro{margin:.2rem 0 .8rem;color:var(--report-muted);font-size:.85rem}@media(max-width:1250px){.vx-accounting .kpis{grid-template-columns:repeat(auto-fit,minmax(170px,1fr))}}@media(max-width:900px){.vx-accounting .report-grid{grid-template-columns:1fr}}@media(max-width:520px){.vx-accounting .expense-line{grid-template-columns:1fr auto}.vx-accounting .expense-line .track{grid-row:2;grid-column:1/-1}.vx-accounting .kpis{grid-template-columns:1fr 1fr}.vx-accounting .kpi{flex-direction:column}}

.vx-accounting .export-menu{position:relative;align-self:end}.vx-accounting .export-menu summary{list-style:none;cursor:pointer;background:#7024ba;color:#fff;padding:.55rem .85rem;border-radius:.5rem;font-size:.8rem;font-weight:600;white-space:nowrap}.vx-accounting .export-menu summary::-webkit-details-marker{display:none}.vx-accounting .export-menu summary span{margin-left:.5rem}.vx-accounting .export-options{position:absolute;right:0;top:calc(100% + .35rem);min-width:10rem;padding:.35rem;z-index:10;background:var(--report-panel);border:1px solid var(--report-border);border-radius:.6rem;box-shadow:0 6px 20px #0002}.vx-accounting .export-options button{display:block;width:100%;text-align:left;border:0}.vx-accounting .export-options button:hover{background:var(--report-tint)}.vx-accounting .quick-filters{display:flex;align-items:center;gap:.45rem;flex-wrap:wrap;margin:.5rem 0}.vx-accounting .quick-filters a{padding:.35rem .65rem;border:1px solid var(--report-border);border-radius:.5rem;text-decoration:none;font-size:.75rem}.vx-accounting .quick-filters span{font-size:.75rem;color:var(--report-muted);margin-left:auto}.vx-accounting .monthly-chart{margin:.5rem 0 1rem;padding:.5rem;border:1px solid var(--report-border);border-radius:.75rem;min-width:0}.vx-accounting .chart-scroll{overflow:auto}.vx-accounting .chart-scroll svg{display:block;margin:auto}.vx-accounting .chart-legend{display:flex;justify-content:center;gap:1rem;font-size:.75rem;color:var(--report-muted);margin:.35rem 0}.vx-accounting .chart-legend span{display:flex;align-items:center;gap:.35rem}.vx-accounting .chart-legend i{width:.65rem;height:.65rem;border-radius:50%;background:#ad83e5}.vx-accounting .chart-legend .legend-line{background:#7932be}.vx-accounting .chart-legend .legend-profit{background:#16a34a}.vx-accounting .comparison-value{display:block;font-variant-numeric:tabular-nums}

.vx-accounting .business-switch{display:flex;flex-wrap:wrap;gap:.45rem;margin:.5rem 0}.vx-accounting .business-switch a{border:1px solid var(--report-border);border-radius:.5rem;padding:.45rem .8rem;text-decoration:none;font-weight:600;font-size:.8rem;background:var(--report-panel)}.vx-accounting .business-switch a[aria-current=true]{background:#6941b5;color:white;border-color:#6941b5}.vx-accounting .workbook-split{display:grid;grid-template-columns:minmax(0,1fr);gap:1rem;align-items:start}.vx-accounting .workbook-split>*{min-width:0}.vx-accounting .workbook-split .monthly-chart{margin:0}.vx-accounting .workbook-split .chart-scroll svg{min-width:0!important}.vx-accounting .filters .export-menu{margin-left:auto}.vx-accounting .report-intro{margin:.25rem 0 .5rem}.vx-accounting .workbook-panel .table{overflow:auto}@media(max-width:600px){.vx-accounting .filters .export-menu{margin-left:0}}

/* Financial tables: keep intrinsic widths inside their own scroll region. */
.vx-accounting .workbook-split,.vx-accounting .workbook-split.with-chart{display:grid;grid-template-columns:minmax(0,1fr);gap:.8rem;min-width:0;max-width:100%}
.vx-accounting .workbook-panel,.vx-accounting .report-grid,.vx-accounting .chart-panel{min-width:0;max-width:100%;box-sizing:border-box}
.vx-accounting .table{display:block;position:relative;width:100%;max-width:100%;min-width:0;overflow:auto!important;contain:inline-size;box-sizing:border-box;border:1px solid var(--report-border);border-radius:.65rem;scrollbar-width:thin;scrollbar-color:#a48ac9 transparent}
.vx-accounting .table table{display:table;width:100%!important;min-width:100%;border-collapse:separate;border-spacing:0;table-layout:auto}
.vx-accounting .table th,.vx-accounting .table td{padding:.75rem .65rem;vertical-align:middle;border-bottom:1px solid var(--report-border);font-size:.8rem;line-height:1.35}
.vx-accounting .table thead th{white-space:normal;overflow-wrap:normal;min-width:4rem;text-align:right;font-size:.75rem;font-weight:650;position:sticky;top:0;z-index:2;background:#42206b;color:#fff}
.vx-accounting .table tbody td{white-space:nowrap;font-variant-numeric:tabular-nums}
.vx-accounting .table tbody th{white-space:normal;text-align:left;font-weight:600}
.vx-accounting .table thead th:first-child{text-align:left;min-width:7rem}
.vx-accounting .workbook-panel .table thead th:first-child,.vx-accounting .workbook-panel .table tbody th:first-child{position:sticky;left:0;z-index:1}
.vx-accounting .workbook-panel .table thead th:first-child{z-index:3}
.vx-accounting .workbook-panel .table tbody th:first-child{background:var(--report-panel);box-shadow:1px 0 0 var(--report-border)}
.vx-accounting .workbook-panel .table tbody tr:nth-child(even) th:first-child,.vx-accounting .table tbody tr.subtotal th:first-child{background:var(--report-tint)}
.vx-accounting .table tbody tr.subtotal td,.vx-accounting .table tbody tr.subtotal th{background:var(--report-tint);font-weight:700;border-top:1px solid var(--report-border)}
.vx-accounting .table tbody tr:last-child>*{border-bottom:0}
.vx-accounting .table tbody tr:not(.subtotal):hover{background:var(--report-tint)}
.vx-accounting .table .report-status{white-space:normal;min-width:6rem;text-align:center;line-height:1.35;border-radius:.5rem}
.vx-accounting .table .amount,.vx-accounting .table .numeric-heading{text-align:right}
.vx-accounting .table .text-heading{text-align:left}
.vx-accounting .workbook-panel .monthly-chart{max-width:100%}
.vx-accounting .workbook-panel .monthly-chart .chart-scroll svg{min-width:360px!important;max-height:210px}
.vx-accounting .table:focus-visible{outline:2px solid #9361d4;outline-offset:3px}
.vx-accounting .streamer-detail{margin-top:1rem}
.vx-accounting .inline-expense-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,13rem),1fr));gap:.8rem;margin:.9rem 0}.vx-accounting .inline-expense-item{display:grid;grid-template-columns:1fr 2fr 1fr auto;gap:.6rem;align-items:end;margin:.6rem 0}.vx-accounting .inline-expenses input,.vx-accounting .inline-expenses select{width:100%;min-width:0}.vx-accounting .inline-expenses{background:var(--report-tint);scroll-margin-top:10rem}.vx-accounting .expense-advanced{border:1px solid var(--report-border);border-radius:.6rem;padding:.8rem;margin:1rem 0}.vx-accounting .expense-advanced summary{cursor:pointer;font-weight:600}.vx-accounting .expense-actions{display:flex;align-items:center;gap:1rem;margin-top:1rem}.vx-accounting .expense-edit-link{display:inline-block;margin:.25rem;padding:.35rem .65rem;background:var(--report-tint);border-radius:.4rem;color:inherit;font-weight:600;text-decoration:none}.vx-accounting .inline-expenses label{font-size:.8rem;font-weight:600}@media(max-width:700px){.vx-accounting .inline-expense-item{grid-template-columns:1fr 1fr}}

.vx-accounting .inline-expenses{background:var(--report-panel);border-color:#bca5df;padding:1.15rem}.vx-accounting .expense-mode{display:flex;gap:.3rem;width:fit-content;padding:.25rem;background:var(--report-tint);border-radius:.65rem;margin:.75rem 0}.vx-accounting .expense-mode button{border:0;font-weight:600}.vx-accounting .expense-mode button[aria-pressed=true]{background:#6941b5;color:white;box-shadow:0 2px 4px #0001}.vx-accounting .inline-expenses input,.vx-accounting .inline-expenses select{background:var(--report-panel);padding:.65rem;border-color:var(--report-border)}.vx-accounting .inline-expenses button:disabled{opacity:.55;cursor:wait}.vx-accounting .expense-feedback{padding:.75rem 1rem;border-radius:.5rem;margin:.75rem 0;background:#e8f7ed;color:#166534}.vx-accounting .expense-feedback.error{background:#fce7eb;color:#9f1239}.dark .vx-accounting .expense-feedback{background:#173326;color:#86efac}.dark .vx-accounting .expense-feedback.error{background:#431c28;color:#fecdd3}.vx-accounting .recurring-panel{background:var(--report-tint);padding:1rem;margin-top:1.25rem}.vx-accounting .recurring-panel h3{font-weight:700;font-size:1rem}.vx-accounting .recurring-panel .table{background:var(--report-panel)}.vx-accounting .recurring-panel .table th{text-align:left}.vx-accounting .recurring-panel .table th:nth-child(3){text-align:right}.vx-accounting .expense-actions{padding-top:.75rem;border-top:1px solid var(--report-border)}.vx-accounting [x-cloak]{display:none!important}

/* Adopt the shared report workspace surfaces and type scale. */
.vxr.vx-accounting{--report-panel:var(--vxw-surface,#fff);--report-border:var(--vxw-border,#dfe5ef);--report-muted:var(--vxw-muted,#64748b);--report-tint:color-mix(in srgb,var(--vxw-accent,#7c3aed) 7%,var(--report-panel));font-size:14px;display:grid;gap:10px}
.vxr.vx-accounting .filters,.vxr.vx-accounting .workbook-panel,.vxr.vx-accounting .chart-panel{border-radius:12px;border-color:var(--report-border);box-shadow:none;padding:14px;margin:0}
.vxr.vx-accounting .accounting-tabs,.vxr.vx-accounting .report-switch{border:0;border-bottom:1px solid var(--report-border);border-radius:0;width:100%;margin:0;padding:0;gap:4px}
.vxr.vx-accounting .accounting-tabs a,.vxr.vx-accounting .report-switch a{background:transparent;color:inherit;border-radius:0;border-bottom:3px solid transparent;padding:9px 11px;font-size:13px}
.vxr.vx-accounting .accounting-tabs a[aria-current=page],.vxr.vx-accounting .report-switch a[aria-current=page]{color:var(--vxw-accent,#7c3aed);border-bottom-color:var(--vxw-accent,#7c3aed)}
.vxr.vx-accounting .report-intro{font-size:14px;margin:0}
.vxr.vx-accounting .filters{gap:12px;align-items:end}
.vxr.vx-accounting .filters input,.vxr.vx-accounting .filters select,.vxr.vx-accounting .filters button,.vxr.vx-accounting .export-menu summary{min-height:44px;font-size:13px}
.vxr.vx-accounting .filters .export-menu summary{display:flex;align-items:center}
.vxr.vx-accounting .quick-filters,.vxr.vx-accounting .business-switch{margin:0}
.vxr.vx-accounting .quick-filters a,.vxr.vx-accounting .business-switch a{font-size:13px;padding:8px 12px}
.vxr.vx-accounting .dashboard{display:grid;gap:16px}
.vxr.vx-accounting .report-grid{align-items:start;gap:16px}
.vxr.vx-accounting .panel-heading h2,.vxr.vx-accounting .panel-heading h3{font-size:16px}
.vxr.vx-accounting .panel-heading small,.vxr.vx-accounting .report-note{font-size:13px}
.vxr.vx-accounting .table thead th{background:var(--report-tint);color:inherit;font-size:12px;padding:8px 10px}
.vxr.vx-accounting .table tbody td,.vxr.vx-accounting .table tbody th{font-size:13px;padding:9px 10px}
.vxr.vx-accounting .table tbody tr.subtotal>*{background:var(--report-tint)}
.vxr.vx-accounting .accounting-stats{grid-template-columns:repeat(5,minmax(0,1fr));gap:14px}
@media(max-width:1250px){.vxr.vx-accounting .accounting-stats{grid-template-columns:repeat(auto-fit,minmax(190px,1fr))}}
@media(max-width:600px){.vxr.vx-accounting .filters,.vxr.vx-accounting .workbook-panel,.vxr.vx-accounting .chart-panel{padding:14px}.vxr.vx-accounting .accounting-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
.vx-accounting .recurring-actions{display:flex;align-items:flex-start;gap:.5rem;flex-wrap:wrap}.vx-accounting .recurring-actions details{min-width:5rem}.vx-accounting .recurring-actions details[open]{min-width:13rem;white-space:normal}.vx-accounting .recurring-actions summary{cursor:pointer;padding:.5rem;font-weight:600}.vx-accounting .recurring-actions label{margin:.5rem 0}
/* Compact title and controls for this report workspace. */
.fi-page:has(.vx-accounting) .fi-header-heading{font-size:clamp(1.2rem, 2vw, 1.55rem);line-height:1.25}
.vxr.vx-accounting .filters{padding:10px 14px}
.vxr.vx-accounting .panel-heading{margin-bottom:.6rem}
.vxr.vx-accounting .panel-heading .report-icon{width:2rem;height:2rem;flex-basis:2rem}
@include('accounting.report-heading-styles')

/* Compact accounting workspace only; retain shared site palette and focus styles. */
.fi-page:has(.vx-accounting) .fi-page-content{gap:12px}
.fi-page:has(.vx-accounting) .vxrs{gap:8px}
.fi-page:has(.vx-accounting) .vxrs-library-header{padding-block:4px}
.vxr.vx-accounting{gap:8px}
.vxr.vx-accounting .accounting-report-heading{margin:0;padding:5px 10px;background:transparent;border-inline-start:0}
.vxr.vx-accounting .accounting-report-heading>div:first-child{display:flex;align-items:baseline;gap:8px;flex-wrap:wrap}
.vxr.vx-accounting .accounting-report-heading p{margin:0}
.vxr.vx-accounting .accounting-report-notes{margin:0;padding:6px 10px}
.vxr.vx-accounting .accounting-tabs a,.vxr.vx-accounting .report-switch a{padding:7px 11px;min-height:36px}
.vxr.vx-accounting .filters{padding:8px 10px;gap:8px 12px}
.vxr.vx-accounting .filters label{gap:3px;font-size:12px}
.vxr.vx-accounting .filters input,.vxr.vx-accounting .filters select,.vxr.vx-accounting .filters button,.vxr.vx-accounting .export-menu summary{min-height:36px;padding:6px 10px}
.vxr.vx-accounting .accounting-quick-tools{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
.vxr.vx-accounting .accounting-quick-tools .quick-filters{flex:1}
.vxr.vx-accounting .quick-filters a{padding:5px 9px;min-height:30px}
.vxr.vx-accounting .accounting-quick-tools .expense-month-picker{padding:0;border:0;background:transparent;align-items:center}
.vxr.vx-accounting .expense-month-picker label{display:flex;align-items:center;gap:6px}
.vxr.vx-accounting .expense-month-picker input{width:auto}
.vxr.vx-accounting .dashboard,.vxr.vx-accounting .report-grid{gap:8px}
.vxr.vx-accounting .accounting-stats{gap:8px}
.vxr.vx-accounting .workbook-panel,.vxr.vx-accounting .chart-panel{padding:10px;border-radius:8px}
.vxr.vx-accounting .panel-heading{gap:8px;margin-bottom:5px}
.vxr.vx-accounting .panel-heading h2,.vxr.vx-accounting .panel-heading h3{font-size:15px}
.vxr.vx-accounting .workbook-panel>h2{margin:0 0 5px;font-size:15px}
.vxr.vx-accounting .workbook-panel p,.vxr.vx-accounting .report-note{margin:4px 0 8px}
.vxr.vx-accounting .table thead th{padding:6px 8px;min-width:3.5rem}
.vxr.vx-accounting .table tbody td,.vxr.vx-accounting .table tbody th{padding:6px 8px}
.vxr.vx-accounting .table .report-status{padding:3px 6px}
.vxr.vx-accounting .expense-line{padding:5px 0}
.vxr.vx-accounting .accounting-profit-review{margin:0;padding:7px 10px;gap:5px 12px}
.vxr.vx-accounting .streamer-detail{margin-top:0}
.vxr.vx-accounting .inline-expense-grid{gap:8px;margin:8px 0}
.vxr.vx-accounting .expense-mode{margin:6px 0}
.vxr.vx-accounting .expense-actions{margin-top:8px;padding-top:8px}
@media(min-width:1100px){
 .vxr.vx-accounting .workbook-split.with-chart{grid-template-columns:minmax(260px,1fr) minmax(0,2fr);gap:10px}
 .vxr.vx-accounting .workbook-split.with-chart .chart-scroll svg{min-width:0!important;max-height:175px}
}
@media(max-width:600px){
 .vxr.vx-accounting .filters input,.vxr.vx-accounting .filters select,.vxr.vx-accounting .filters button,.vxr.vx-accounting .export-menu summary{min-height:44px}
 .vxr.vx-accounting .accounting-quick-tools .expense-month-picker{width:100%;flex-wrap:wrap}
 .vxr.vx-accounting .accounting-report-heading>div:first-child{display:block}
}

/* Monthly expense entry: compact, workbook-style form, without full-width fields. */
.vxr.vx-accounting .inline-expenses{width:min(100%,760px);justify-self:start;padding:12px 16px}
.vxr.vx-accounting .inline-expenses .expense-frequency{margin:8px 0}
.vxr.vx-accounting .expense-entry-toolbar{display:flex;align-items:end;justify-content:space-between;gap:12px;margin:6px 0}
.vxr.vx-accounting .expense-entry-toolbar p{max-width:38ch;margin:0}
.vxr.vx-accounting .expense-entry-toolbar label{min-width:170px}
.vxr.vx-accounting .inline-expenses form>.inline-expense-grid{display:grid;grid-template-columns:1fr;gap:0;margin:8px 0;border:1px solid var(--report-border);border-radius:8px;overflow:hidden}
.vxr.vx-accounting .expense-amount-row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:5px 10px;border-bottom:1px solid var(--report-border)}
.vxr.vx-accounting .expense-amount-row:last-child{border-bottom:0}
.vxr.vx-accounting .expense-currency{display:flex;align-items:center;gap:6px;width:150px;flex-shrink:0;color:var(--report-muted)}
.vxr.vx-accounting .expense-currency input{text-align:right;font-variant-numeric:tabular-nums;padding:5px 8px;min-height:34px}
.vxr.vx-accounting .expense-entry-total{display:flex;justify-content:space-between;align-items:center;background:var(--report-tint);border-radius:6px;padding:9px 10px;font-weight:600}
.vxr.vx-accounting .expense-entry-total strong{font-size:16px;font-variant-numeric:tabular-nums}
.vxr.vx-accounting .expense-notes{margin:8px 0}
.vxr.vx-accounting .expense-notes summary{cursor:pointer;font-size:13px;font-weight:600;padding:4px 0}
.vxr.vx-accounting .expense-notes label{margin-top:5px}
.vxr.vx-accounting .expense-actions{justify-content:flex-end}
@media(max-width:600px){
 .vxr.vx-accounting .inline-expenses{padding:10px}
 .vxr.vx-accounting .expense-entry-toolbar{align-items:stretch;flex-direction:column}
 .vxr.vx-accounting .expense-currency{width:125px}
 .vxr.vx-accounting .expense-currency input{min-height:44px}
}

.vxr.vx-accounting .inline-expenses{width:min(100%,960px)}
.vxr.vx-accounting .inline-expense-item{grid-template-columns:minmax(0,2fr) minmax(0,1.35fr) minmax(100px,.8fr) auto;gap:8px;margin:6px 0}
.vxr.vx-accounting .inline-expense-item input,.vxr.vx-accounting .inline-expense-item select{min-height:36px;padding:6px 8px}
.vxr.vx-accounting .expense-items>button{margin:8px 0 12px;color:var(--vxw-accent,#6941b5);border-color:var(--report-border)}
.vxr.vx-accounting .expense-category-summary{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 16px;border:1px solid var(--report-border);border-radius:8px;padding:6px 12px;margin:6px 0 8px}
.vxr.vx-accounting .expense-category-summary>div{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:7px 0;font-size:13px}
.vxr.vx-accounting .expense-category-summary strong{font-variant-numeric:tabular-nums}
@media(max-width:700px){.vxr.vx-accounting .inline-expense-item{grid-template-columns:1fr 1fr}.vxr.vx-accounting .expense-category-summary{grid-template-columns:1fr}.vxr.vx-accounting .inline-expense-item input,.vxr.vx-accounting .inline-expense-item select{min-height:44px}}

.vxr.vx-accounting .accounting-export-actions{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-left:auto}
.vxr.vx-accounting .accounting-export-actions button{background:var(--report-panel);color:var(--vxw-accent,#6941b5);border-color:var(--report-border);font-weight:650;min-width:64px}
.vxr.vx-accounting .accounting-export-actions button:hover{background:var(--report-tint)}
.vxr.vx-accounting>.expense-edit-link{justify-self:start;margin:0;padding:8px 10px}
.vxr.vx-accounting>.inline-expenses{width:min(100%,1100px)}
@media(max-width:600px){.vxr.vx-accounting .accounting-export-actions{margin-left:0;width:100%}.vxr.vx-accounting .accounting-export-actions button{flex:1}}

/* Accounting overview: consistent compact cards, readable full-width workbook tables. */
.vxr.vx-accounting .accounting-visuals{grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.vxr.vx-accounting .accounting-visuals .chart-panel{height:100%;margin:0;padding:14px}
.vxr.vx-accounting .accounting-visuals .monthly-chart{border:0;padding:0;margin:6px 0 0}
.vxr.vx-accounting .accounting-visuals .chart-scroll svg{min-width:0!important;max-height:210px}
.vxr.vx-accounting .accounting-visuals .table{max-height:220px}
.vxr.vx-accounting .accounting-stats{margin-bottom:2px}
.vxr.vx-accounting .workbook-panel .table{max-height:36rem}
.vxr.vx-accounting .export-label{font-size:12px;font-weight:600;color:var(--report-muted)}
.vxr.vx-accounting .accounting-export-actions button{min-width:68px}
.vxr.vx-accounting .table tbody tr.subtotal>*{font-weight:750}
.vxr.vx-accounting .report-switch a[aria-current=page]{background:var(--report-tint);border-radius:5px 5px 0 0}
@media(max-width:900px){.vxr.vx-accounting .accounting-visuals{grid-template-columns:1fr}}
@media print{.fi-topbar,.vxrs-topnav,.vx-accounting nav,.vx-accounting .filters,.vx-accounting .accounting-quick-tools,.vx-accounting .expense-edit-link{display:none!important}.vx-accounting .table{max-height:none;overflow:visible!important;contain:none}.vx-accounting .chart-panel{break-inside:avoid}}

/* Monthly reports have at most 13 rows per year: avoid nested vertical scrolling.
   Explicit table layout overrides generic workspace sticky/pagination styles. */
.vxr.vx-accounting .workbook-panel .workbook-table{max-height:none;overflow-x:auto!important;overflow-y:hidden!important}
.vxr.vx-accounting .table table{display:table!important}
.vxr.vx-accounting .table thead{display:table-header-group!important;position:static!important;inset:auto!important}
.vxr.vx-accounting .table thead tr{display:table-row!important;position:static!important;inset:auto!important}
.vxr.vx-accounting .table thead th{top:0!important;bottom:auto!important;z-index:4;background:var(--report-panel);background:color-mix(in srgb,var(--report-panel) 93%,#6941b5)}
.vxr.vx-accounting .workbook-panel .workbook-table thead th{position:static!important}
.vxr.vx-accounting .workbook-panel .workbook-table thead th:first-child{position:sticky!important;left:0;top:auto!important;z-index:5}
.vxr.vx-accounting .month-detail-links{display:flex;flex-wrap:wrap;gap:3px 8px;font-size:11px;font-weight:400;line-height:1.35;margin-top:3px}
.vxr.vx-accounting .month-detail-links a{margin:0;padding:0;background:transparent;text-decoration:underline}
.vxr.vx-accounting .workbook-table tbody th:first-child{min-width:145px}
@include('accounting.overview-styles')
@include('accounting.mockup-styles')
@include('accounting.center.styles')
</style>
<div class="vxr vx-accounting" data-vx-no-pagination>@include('accounting.center.nav')
@if($historyMode ?? false)
    @include('accounting.history')
@elseif($centerMode ?? false)
    @if($businesses->isEmpty())
        <p>No businesses are assigned to your Accounting account. Contact the owner for access.</p>
    @else
        @include($report === 'overview' ? 'accounting.center.overview' : 'accounting.center.streamer')
    @endif
@elseif($report==='loans')
    @include('accounting.native-loans')
@else
    @include('accounting.report-content',['nativeAccounting'=>true])
@endif</div>
</x-filament-panels::page>