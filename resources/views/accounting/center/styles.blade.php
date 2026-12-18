/* Accounting center: compact overview and streamer records, matching the workbook palette. */
.vx-accounting .vx-center-nav{display:flex;align-items:center;gap:4px;flex-wrap:wrap;border-bottom:1px solid var(--report-border);padding:0 0 6px;margin:0}
.vx-accounting .vx-center-nav a{display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border-radius:7px;text-decoration:none;font-size:13px;font-weight:650;color:inherit}
.vx-accounting .vx-center-nav a:hover{background:var(--report-tint)}
.vx-accounting .vx-center-nav a[aria-current=page]{background:linear-gradient(135deg,#7629d1,#5711a5);color:#fff}
.vx-center{display:grid;gap:10px;min-width:0}
.vx-center .center-head{display:flex;align-items:flex-end;justify-content:space-between;gap:10px;flex-wrap:wrap}
.vx-center .center-head h2{font-size:20px;font-weight:750;margin:0;letter-spacing:-.02em}
.vx-center .center-head p{margin:2px 0 0;color:var(--report-muted);font-size:13px}
.vx-center .center-filters{display:flex;align-items:end;gap:8px;flex-wrap:wrap;padding:8px 10px;border:1px solid var(--report-border);border-radius:9px;background:var(--report-panel)}
.vx-center .center-filters label{display:grid;gap:3px;font-size:12px;font-weight:600}
.vx-center .center-filters :is(input,select,button,a){min-height:36px;padding:6px 10px;border:1px solid var(--report-border);border-radius:7px;background:var(--report-panel);color:inherit;font-size:13px}
.vx-center .center-filters button{background:#6820bd;color:#fff;border-color:#6820bd;font-weight:650;cursor:pointer}
.vx-center .center-filters .quick{display:flex;gap:4px;flex-wrap:wrap;margin-left:auto}
.vx-center .center-filters .quick a{text-decoration:none;font-size:12px;min-height:30px;padding:5px 9px;display:inline-flex;align-items:center}
.vx-center .stat-strip{display:grid;grid-template-columns:repeat(auto-fit,minmax(118px,1fr));border:1px solid var(--report-border);border-radius:9px;background:var(--report-panel);overflow:hidden}
.vx-center .stat-strip>div{padding:8px 11px;border-right:1px solid var(--report-border);min-width:0}
.vx-center .stat-strip>div:last-child{border-right:0}
.vx-center .stat-strip span{display:block;font-size:11px;font-weight:600;color:var(--report-muted);white-space:nowrap}
.vx-center .stat-strip strong{display:block;font-size:16px;font-weight:750;font-variant-numeric:tabular-nums;white-space:nowrap;letter-spacing:-.02em}
.vx-center .stat-strip .is-profit strong{color:#16683e}.dark .vx-center .stat-strip .is-profit strong{color:#86efac}
.vx-center .stat-strip .is-loss strong{color:#b42332}.dark .vx-center .stat-strip .is-loss strong{color:#fca5a5}
.vx-center .center-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.6fr);gap:10px;align-items:start}
.vx-center .panel{border:1px solid var(--report-border);border-radius:9px;background:var(--report-panel);padding:10px 12px;min-width:0}
.vx-center .panel h3{font-size:14px;font-weight:700;margin:0 0 6px;display:flex;align-items:center;justify-content:space-between;gap:8px}
.vx-center .panel h3 small{font-weight:500;color:var(--report-muted);font-size:12px}
.vx-center .panel .note{font-size:12px;color:var(--report-muted);margin:0 0 6px}
.vx-center .flow{display:grid;gap:0;font-size:13px}
.vx-center .flow>div{display:flex;justify-content:space-between;gap:10px;padding:5px 0;border-bottom:1px solid var(--report-border)}
.vx-center .flow>div:last-child{border-bottom:0}
.vx-center .flow .op{color:var(--report-muted);width:1.1em;display:inline-block}
.vx-center .flow .result{font-weight:700}
.vx-center .flow strong{font-variant-numeric:tabular-nums;white-space:nowrap}
.vx-center .ctable{overflow:auto;border:1px solid var(--report-border);border-radius:8px;max-width:100%}
.vx-center .ctable table{width:100%;border-collapse:separate;border-spacing:0;font-size:13px}
.vx-center .ctable :is(th,td){padding:6px 9px;border-bottom:1px solid var(--report-border);white-space:nowrap;text-align:right;font-variant-numeric:tabular-nums}
.vx-center .ctable :is(th,td).text{text-align:left}
.vx-center .ctable td.text.wrap{white-space:normal;min-width:12rem}
.vx-center .ctable thead th{position:sticky;top:0;background:#32164f;color:#fff;font-size:12px;font-weight:650;z-index:1}
.vx-center .ctable tfoot :is(th,td){background:var(--report-tint);font-weight:750;border-bottom:0}
.vx-center .ctable tbody tr:hover{background:var(--report-tint)}
.vx-center .ctable tbody tr[aria-current=true]{background:var(--report-tint);box-shadow:inset 3px 0 0 #6820bd}
.vx-center .ctable a{color:inherit;text-decoration:underline;text-underline-offset:3px;font-weight:600}
.vx-center .neg{color:#b42332}.dark .vx-center .neg{color:#fca5a5}
.vx-center .pill{display:inline-block;padding:1px 7px;border-radius:999px;font-size:11px;font-weight:650;background:#fdf0d5;color:#8a4b06}
.dark .vx-center .pill{background:#4a3410;color:#fcd38d}
.vx-center .pill.ok{background:#dcf5e8;color:#145b36}.dark .vx-center .pill.ok{background:#234d37;color:#bcf5d3}
.vx-center .breakdown{border:1px solid #bca5df;border-radius:10px;background:var(--report-panel);padding:12px 14px;scroll-margin-top:7rem}
.vx-center .breakdown header{display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;margin-bottom:8px}
.vx-center .breakdown header h3{font-size:16px;font-weight:750;margin:0}
.vx-center .breakdown header p{margin:2px 0 0;font-size:12px;color:var(--report-muted)}
.vx-center .breakdown ol{margin:0;padding:0;list-style:none;display:grid;gap:6px}
.vx-center .breakdown li{display:grid;grid-template-columns:minmax(9rem,12rem) minmax(0,1fr) auto;gap:10px;align-items:baseline;padding:7px 9px;border-radius:7px;background:var(--report-tint)}
.vx-center .breakdown li>strong:last-child{font-variant-numeric:tabular-nums;white-space:nowrap;font-size:14px}
.vx-center .breakdown li .why{font-size:12px;color:var(--report-muted)}
.vx-center .breakdown li .why code{font-family:inherit;font-weight:650;color:inherit}
.vx-center .breakdown li.total{background:#6820bd14;border:1px solid #bca5df}
.vx-center .breakdown .sub{margin:4px 0 0;padding:0;list-style:none;font-size:12px}
.vx-center .breakdown .sub li{display:flex;justify-content:space-between;gap:10px;background:transparent;padding:2px 0;grid-template-columns:none}
.vx-center .breakdown .excluded{margin-top:8px;font-size:12px;color:var(--report-muted)}
.vx-center .breakdown a{color:inherit;text-decoration:underline;text-underline-offset:3px}
.vx-center .center-sections{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;align-items:start}
.vx-center .empty{padding:10px;border-radius:7px;background:var(--report-tint);color:var(--report-muted);font-size:13px;margin:0}
@media(max-width:1000px){.vx-center .center-grid,.vx-center .center-sections{grid-template-columns:1fr}}
@media(max-width:600px){.vx-center .breakdown li{grid-template-columns:1fr auto}.vx-center .breakdown li .why{grid-column:1/-1;grid-row:2}.vx-center .center-filters .quick{margin-left:0}.vx-center .center-filters :is(input,select,button,a){min-height:44px}}
@media print{.vx-accounting .vx-center-nav,.vx-center .center-filters{display:none!important}.vx-center .ctable{overflow:visible}}
