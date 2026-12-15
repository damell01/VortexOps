.vxr.vx-accounting {
    --mockup-accent:#6521d0;
    --mockup-line:#d7cfea;
    --mockup-tint:#f1eafa;
}
.dark .vxr.vx-accounting {--mockup-accent:#c7a8ff;--mockup-line:#4c3c62;--mockup-tint:#34264a}
.vx-accounting .accounting-mockup-header,.vx-accounting .accounting-mockup-controls,.vx-accounting .accounting-mockup-panel-heading,.vx-accounting .accounting-mockup-pagination,.vx-accounting .accounting-mockup-pagination > div {display:flex;align-items:center;gap:.8rem;flex-wrap:wrap}
.vx-accounting .accounting-mockup-header {justify-content:space-between;margin:.35rem 0 0}
.vx-accounting .accounting-mockup-header h2 {font-size:clamp(1.4rem,2.3vw,2rem);letter-spacing:-.035em;font-weight:750;margin:0}
.vx-accounting .accounting-mockup-controls :is(select,summary,a),.vx-accounting .accounting-mockup-panel-heading input {border:1px solid var(--mockup-line);border-radius:.65rem;background:var(--report-panel);padding:.6rem .85rem;color:inherit}
.vx-accounting .accounting-mockup-controls summary,.vx-accounting .accounting-mockup-controls a {display:flex;align-items:center;gap:.5rem;cursor:pointer;list-style:none;text-decoration:none}
.vx-accounting .accounting-mockup-controls summary::-webkit-details-marker {display:none}
.vx-accounting .accounting-mockup-controls svg {width:1.15rem;height:1.15rem}
.vx-accounting .accounting-mockup-controls .accounting-mockup-primary {background:#6320cc;border-color:#6320cc;color:white;font-weight:700}
.vx-accounting .accounting-mockup-menu {position:relative}
.vx-accounting .accounting-mockup-popover {position:absolute;right:0;top:calc(100% + .35rem);z-index:12;display:grid;gap:.5rem;min-width:12rem;background:var(--report-panel);border:1px solid var(--mockup-line);border-radius:.75rem;padding:.75rem;box-shadow:0 .4rem 1.4rem #21083d20}
.vxr.vx-accounting .accounting-mockup-tabs {display:flex;gap:.4rem;align-items:center;flex-wrap:wrap;border-bottom:1px solid var(--mockup-line);margin:0 0 .25rem}
.vxr.vx-accounting .accounting-mockup-tabs a {text-decoration:none;background:transparent;color:inherit;padding:.65rem .9rem;border-bottom:3px solid transparent;font-weight:600}
.vxr.vx-accounting .accounting-mockup-tabs a[aria-current=page] {border-color:var(--mockup-accent);color:var(--mockup-accent)}
.vx-accounting .accounting-mockup-kpis {display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.85rem}
.vx-accounting .accounting-mockup-kpis > div,.vx-accounting .accounting-mockup-panel {border:1px solid var(--mockup-line);border-radius:1rem;background:var(--report-panel)}
.vx-accounting .accounting-mockup-kpis > div {display:flex;align-items:center;gap:.9rem;padding:1rem;min-width:0}
.vx-accounting .accounting-mockup-kpis strong {display:block;font-size:clamp(1.1rem,1.9vw,1.7rem);font-weight:750;letter-spacing:-.025em;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.vx-accounting .accounting-mockup-kpis svg,.vx-accounting .accounting-mockup-panel-heading svg {color:var(--mockup-accent);width:2rem;height:2rem;flex:none}
.vx-accounting .accounting-mockup-panel {padding:1rem;min-width:0}
.vx-accounting .accounting-mockup-panel-heading {margin-bottom:.8rem}
.vx-accounting .accounting-mockup-panel-heading h2 {margin:0;line-height:1.25;font-size:clamp(1.1rem,1.6vw,1.5rem);font-weight:750}
.vx-accounting .accounting-mockup-panel-heading p {margin:.25rem 0 0;color:var(--report-muted)}
.vx-accounting .accounting-mockup-panel-heading input {margin-left:auto;width:min(100%,19rem)}
.vx-accounting .accounting-mockup-scroll {overflow-x:auto}
.vxr.vx-accounting .accounting-mockup-table {display:table;min-width:37rem;border-collapse:separate;border-spacing:0}
.vxr.vx-accounting .accounting-mockup-table thead {display:table-header-group;position:static}
.vxr.vx-accounting .accounting-mockup-table tr {display:table-row;position:static;background:transparent}
.vxr.vx-accounting .accounting-mockup-table th,.vxr.vx-accounting .accounting-mockup-table td {display:table-cell;position:static;padding:.6rem .65rem;white-space:normal;border-bottom:1px solid var(--mockup-line);font-variant-numeric:tabular-nums}
.vxr.vx-accounting .accounting-mockup-table thead th {background:transparent;color:var(--report-muted);font-size:.82rem}
.vxr.vx-accounting .accounting-mockup-table :is(td,th):not(:first-child) {text-align:right}
.vxr.vx-accounting .accounting-mockup-table tbody th button {display:flex;align-items:center;gap:.7rem;color:inherit;background:transparent;border:0;padding:.15rem 0;text-align:left;font-weight:700}
.vx-accounting .accounting-mockup-table tbody th button span {font-size:1.3rem;color:var(--mockup-accent);line-height:1}
.vx-accounting .accounting-mockup-table .is-expanded > tr:first-child {background:var(--mockup-tint)}
.vx-accounting .accounting-mockup-table .accounting-mockup-detail td {background:var(--mockup-tint);padding-left:2.2rem;text-align:left}
.vx-accounting .accounting-mockup-detail p {margin:.25rem 0}
.vx-accounting .accounting-mockup-table progress {width:5rem;height:.65rem;vertical-align:middle;margin-right:.35rem;accent-color:var(--mockup-accent)}
.vx-accounting .accounting-mockup-pagination {padding-top:1rem;font-size:.82rem}
.vx-accounting .accounting-mockup-pagination label {display:flex;align-items:center;gap:.4rem}
.vx-accounting .accounting-mockup-pagination > div {margin-left:auto}
.vx-accounting .accounting-mockup-pagination button {color:inherit;background:var(--report-panel);border-color:var(--mockup-line)}
.vx-accounting .accounting-mockup-pagination button:disabled {opacity:.45;cursor:default}
.vx-accounting .accounting-mockup-raw > summary {cursor:pointer;color:var(--mockup-accent);font-weight:650;padding:.55rem 0}
@media(max-width:720px){
    .vx-accounting .accounting-mockup-kpis {grid-template-columns:repeat(2,minmax(0,1fr))}
    .vx-accounting .accounting-mockup-panel-heading input {margin-left:0}
    .vx-accounting .accounting-mockup-menu .accounting-mockup-popover {left:0;right:auto}
}
@media print {.vx-accounting .accounting-mockup-controls,.vx-accounting .accounting-mockup-pagination {display:none}}
.accounting-portal.vx-accounting {box-sizing:border-box;display:grid;gap:1rem;margin-inline:auto;max-width:96rem;--report-panel:#fff;--report-muted:#514968}
.accounting-portal .accounting-mockup-header {background:transparent;color:inherit;padding:0}
.vx-accounting .accounting-mockup-panel-heading select,.vx-accounting .accounting-mockup-detail-link {border:1px solid var(--mockup-line);border-radius:.65rem;background:var(--report-panel);padding:.55rem .8rem;color:inherit}
.vx-accounting .accounting-mockup-detail-link {margin-left:auto}
.vx-accounting [x-cloak] {display:none!important}
.vx-accounting #accounting-report-top {scroll-margin-top:12rem}
.vx-accounting .accounting-sheet {min-width:0}
.vx-accounting .accounting-sheet-scroll {overflow:auto;max-height:65vh;border:1px solid var(--mockup-line);background:var(--report-panel);border-radius:.35rem}
.vxr.vx-accounting .accounting-sheet table {display:table;min-width:62rem;border-collapse:separate;border-spacing:0}
.vxr.vx-accounting .accounting-sheet thead {display:table-header-group;position:sticky;top:0;z-index:2}
.vxr.vx-accounting .accounting-sheet tr {display:table-row;position:static}
.vxr.vx-accounting .accounting-sheet :is(th,td) {display:table-cell;position:static;padding:.45rem .65rem;border-right:1px solid var(--mockup-line);border-bottom:1px solid var(--mockup-line);white-space:nowrap;text-align:left;font-variant-numeric:tabular-nums}
.vxr.vx-accounting .accounting-sheet thead th,.vx-accounting .accounting-sheet-subtotal,.vx-accounting .accounting-sheet tfoot {background:var(--mockup-tint);color:inherit}
.vx-accounting .accounting-sheet-letters,.vx-accounting .accounting-sheet-index {background:var(--report-panel);color:var(--report-muted)}
.vx-accounting .accounting-sheet tbody {counter-reset:sheet-row 1}
.vx-accounting .accounting-sheet tbody tr {counter-increment:sheet-row}
.vx-accounting .accounting-sheet tbody .accounting-sheet-index::before {content:counter(sheet-row)}
.vx-accounting .accounting-sheet .accounting-sheet-number,.vx-accounting .accounting-sheet tfoot td {text-align:right}
.vx-accounting .accounting-sheet thead a {color:inherit;text-decoration:none}
.vx-accounting .accounting-sheet tfoot {position:sticky;bottom:0;font-weight:750}
.vx-accounting .accounting-sheet-actions {display:flex;justify-content:flex-end;gap:.5rem;margin-bottom:.5rem}
.vx-accounting .accounting-sheet :is(th,td) button,.vx-accounting .accounting-sheet-actions button {color:inherit;background:var(--report-panel);border:1px solid var(--mockup-line);padding:.25rem .55rem;border-radius:.35rem}
.vx-accounting .accounting-channel-options {max-height:18rem;overflow:auto}
.vx-accounting .accounting-channel-options label {display:flex;align-items:center;gap:.4rem}
.vx-accounting .accounting-workbook-header {gap:0;align-items:center;border-bottom:1px solid var(--mockup-line);margin:0}
.vx-accounting .accounting-workbook-header h2 {padding:.9rem .35rem;font-size:clamp(1.4rem,2.8vw,2.15rem)}
.vx-accounting .accounting-workbook-exports {display:flex;align-items:center;gap:.7rem;flex-wrap:wrap;margin:.35rem}
.vx-accounting .accounting-workbook-exports a {display:inline-flex;gap:.55rem;align-items:center;border:1px solid var(--mockup-line);background:var(--report-panel);border-radius:.55rem;color:inherit;text-decoration:none;padding:.65rem .9rem;font-weight:600}
.vx-accounting .accounting-workbook-exports svg {width:1.2rem;height:1.2rem}
.vx-accounting .accounting-workbook-exports .accounting-workbook-download {background:#590ce4;border-color:#590ce4;color:white}
.vx-accounting .accounting-workbook-header .accounting-mockup-controls {width:100%;padding:.8rem .35rem;border-top:1px solid var(--mockup-line);gap:.65rem}
.vx-accounting .accounting-workbook-select,.vx-accounting .accounting-workbook-expand {display:flex;align-items:center;gap:.35rem;font-weight:600}
.vx-accounting .accounting-workbook-select {border:1px solid var(--mockup-line);border-radius:.55rem;padding-left:.65rem;background:var(--report-panel)}
.vx-accounting .accounting-workbook-select select {background:transparent;border:0;padding:.55rem 1.7rem .55rem .2rem;max-width:100%}
.vx-accounting .accounting-workbook-expand input {accent-color:#590ce4}
.vx-accounting .accounting-sheet-scroll {max-height:66vh;border-radius:0}
.vxr.vx-accounting .accounting-sheet thead th {background:var(--mockup-tint);color:inherit;font-size:.94rem;font-weight:750}
.vxr.vx-accounting .accounting-sheet .accounting-sheet-letters td {text-align:center;background:var(--report-panel);font-size:.78rem}
.vxr.vx-accounting .accounting-sheet .accounting-sheet-index {width:2.75rem;text-align:center;color:var(--report-muted);font-size:.78rem}
.vxr.vx-accounting .accounting-sheet .accounting-sheet-tree-cell {padding-inline-start:calc(.65rem + var(--sheet-depth) * 1.35rem);position:relative}
.vx-accounting .accounting-sheet-tree-child::before {content:"";position:absolute;left:calc(.3rem + var(--sheet-depth) * 1.35rem);top:0;width:.45rem;height:55%;border-bottom:1px solid var(--mockup-line);border-left:1px solid var(--mockup-line)}
.vxr.vx-accounting .accounting-sheet .accounting-sheet-tree-cell button {background:transparent;border:0;padding:0;font-weight:750}
.vx-accounting .accounting-sheet-expander {display:inline-grid;place-items:center;width:1.05rem;height:1.05rem;border:1px solid var(--mockup-line);background:var(--report-panel);border-radius:.25rem;margin-right:.35rem;line-height:1}
.vx-accounting .accounting-sheet tfoot {box-shadow:0 -1px var(--mockup-line)}
.vx-accounting .accounting-sheet + .accounting-mockup-tabs {border-top:1px solid var(--mockup-line);border-bottom:0;padding:.25rem 0}
.accounting-portal-brand {display:flex;align-items:center;gap:1rem}
.accounting-portal-brand img {width:8rem;height:1.9rem;object-fit:contain;object-position:left}
.accounting-portal-brand span {padding-left:1rem;border-left:1px solid #ffffff70}
@media(max-width:600px){.vx-accounting .accounting-workbook-header .accounting-mockup-controls {gap:.45rem}.accounting-portal-brand {gap:.5rem}.accounting-portal-brand span {padding-left:.5rem}}
.vxrs:has(.accounting-workbook-header) > .vxrs-topnav {display:none}
.vx-accounting .accounting-channel-tools {display:flex;gap:.35rem;justify-content:space-between}
.vx-accounting .accounting-channel-tools button {font-size:.75rem;padding:.25rem .5rem}

/* Consistent reference styling for existing classic reports and accounting portal. */
.vxr.vx-accounting .accounting-mockup-tabs,.vxr.vx-accounting .accounting-tabs,.vxr.vx-accounting .report-switch{border:0;gap:6px;flex-wrap:wrap}
.vxr.vx-accounting .accounting-mockup-tabs a,.vxr.vx-accounting .accounting-tabs a,.vxr.vx-accounting .report-switch a{border:1px solid var(--mockup-line);border-radius:8px;background:var(--report-panel);padding:8px 14px}
.vxr.vx-accounting .accounting-mockup-tabs a[aria-current=page],.vxr.vx-accounting .accounting-tabs a[aria-current=page],.vxr.vx-accounting .report-switch a[aria-current=page]{background:#6521b9;color:white;border-color:#6521b9}
.vx-accounting .accounting-mockup-kpis,.vx-accounting .accounting-kpi-grid{gap:0;border:1px solid var(--mockup-line);border-radius:9px;overflow:hidden;background:var(--report-panel)}
.vx-accounting .accounting-mockup-kpis>div,.vx-accounting .accounting-kpi-grid>.accounting-metric{border:0;border-inline-end:1px solid var(--mockup-line);border-radius:0;padding:10px 12px}
.vx-accounting .accounting-mockup-kpis strong{font-size:clamp(15px,1.3vw,20px)}
.vx-accounting .accounting-mockup-panel{padding:10px;border-radius:9px}
.vxr.vx-accounting .accounting-mockup-table thead th,.vxr.vx-accounting .table thead th{background:var(--mockup-tint);color:inherit;font-weight:700}
.vxr.vx-accounting .accounting-mockup-table th,.vxr.vx-accounting .accounting-mockup-table td{padding:7px 10px}
.vx-accounting .accounting-sheet-scroll{max-height:none;border-radius:8px}
.vxr.vx-accounting .accounting-sheet :is(th,td){border-inline-end:0}
.vx-accounting .accounting-sheet tfoot,.vx-accounting .accounting-sheet-subtotal{background:color-mix(in srgb,var(--report-panel) 80%,#9360d4)}
.vx-accounting .accounting-mockup-raw>summary{padding:9px 12px;border:1px solid var(--mockup-line);border-radius:7px}
.vx-accounting .accounting-mockup-header h2{font-size:24px}
.vx-accounting .accounting-mockup-controls :is(select,summary,a){padding:7px 10px;border-radius:7px}
@media(max-width:600px){.vx-accounting .accounting-mockup-kpis>div,.vx-accounting .accounting-kpi-grid>.accounting-metric{border-bottom:1px solid var(--mockup-line)}}
