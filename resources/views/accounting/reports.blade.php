<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ ucfirst($report) }} report · VortexOps</title>
    <style>
        :root { font: 1rem/1.5 system-ui, sans-serif; color: #211932; background: #f8f7fb; }
        body { margin: 0; }
        header { background: #25153f; color: white; }
        header, main { padding: 1rem clamp(1rem, 4vw, 3rem); }
        header, .filters { display: flex; align-items: end; flex-wrap: wrap; gap: 1rem; }
        header { justify-content: space-between; align-items: center; }
        h1 { margin-bottom: .25rem; }
        label { display: grid; gap: .25rem; }
        input, select, button { font: inherit; padding: .45rem .65rem; border-radius: .4rem; border: 1px solid #706580; }
        button { background: #5924a8; color: white; cursor: pointer; }
        button.secondary { background: white; color: #452178; }
        .table { overflow: auto; background: white; border: 1px solid #dcd6e6; border-radius: .5rem; }
        table { border-collapse: collapse; width: 100%; }
        th, td { padding: .65rem .75rem; border-bottom: 1px solid #e9e4f0; text-align: left; }
        thead { background: #eee8f8; } th { white-space: normal; } tbody tr:hover { background:#faf8ff; } .subtotal { background:#eee8f8;font-weight:600; } .report-switch a[aria-current=page] { background:#5924a8;color:white;border-radius:.5rem;padding:.4rem .8rem;text-decoration:none; } .report-switch {align-items:center;flex-wrap:wrap;}
        .amount { text-align: right; font-variant-numeric: tabular-nums; }
        .errors { color: #8b1930; }
        .dashboard { margin: 1.5rem 0; }
        .kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:1rem; }
        .kpi,.chart-panel { background:white;border:1px solid #dcd6e6;border-radius:.75rem;padding:1rem; }
        .kpi strong { display:block;font-size:1.6rem; font-variant-numeric:tabular-nums; }
        .chart-panel { margin-top:1rem; }
        .chart-row { display:grid;grid-template-columns:5rem minmax(0,1fr) 8rem;gap:.5rem;align-items:center;margin:.5rem 0; }
        .track { display:flex;background:#f0edf5;height:1rem;position:relative;border-radius:.25rem;overflow:hidden; }
        .track span { display:block;height:100%; }
        .chart-value { text-align:right;font-variant-numeric:tabular-nums; }
        .report-switch { display:flex;gap:1rem;margin:1rem 0; }
        .report-switch a { color:#452178; }
        @media print { header,nav,.filters,.report-switch {display:none!important} .chart-panel,.kpi {break-inside:avoid} }
    @include('accounting.report-heading-styles')
        .accounting-tabs{display:flex;gap:6px;flex-wrap:wrap;border-bottom:1px solid #dcd6e6;margin-bottom:8px}.accounting-tabs a{padding:8px 12px;color:#452178;text-decoration:none}.accounting-tabs a[aria-current=page]{border-bottom:3px solid #6941b5;font-weight:650}
        .accounting-export-actions{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto}.filters{gap:10px;padding:10px;background:white;border:1px solid #dcd6e6;border-radius:8px;margin-bottom:10px}
        .business-switch{display:none}.quick-filters{display:flex;gap:8px;flex-wrap:wrap;margin:8px 0}.quick-filters a{padding:5px 9px;border:1px solid #dcd6e6;border-radius:5px;color:#452178;text-decoration:none}
        .workbook-panel{background:white;border:1px solid #dcd6e6;border-radius:8px;padding:12px;margin:10px 0;min-width:0}.panel-heading{display:flex;align-items:center;gap:8px}.panel-heading h2,.panel-heading h3{margin:0;font-size:16px}.report-icon{display:inline-flex;width:24px;height:24px;color:#6941b5;flex-shrink:0}.report-icon svg{width:24px;height:24px}.report-note{font-size:13px;color:#625975}.workbook-split{min-width:0}.table{max-width:100%;max-height:34rem}th,td{padding:8px 10px;font-size:13px}thead th{position:sticky;top:0;background:#eee8f8}.report-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,360px),1fr));gap:10px}.expense-line{display:grid;grid-template-columns:1fr 1fr auto;gap:8px;align-items:center}.chart-scroll{overflow:auto}.chart-scroll svg{max-width:100%}.chart-legend{display:flex;gap:12px;flex-wrap:wrap;font-size:12px}.report-status{font-size:12px}.report-switch{margin:8px 0}.report-switch a{padding:6px 10px}.dashboard{margin:10px 0}main{padding-top:12px}header{padding-block:10px}
        @media(max-width:600px){.accounting-export-actions{margin-left:0;width:100%}.accounting-export-actions button{flex:1}}
        @media print{.quick-filters,.accounting-export-actions,.accounting-report-notes{display:none!important}.table{max-height:none;overflow:visible}}
@include('accounting.overview-styles')
@include('accounting.mockup-styles')
</style>
</head>
<body>
    <header>
        <div class="accounting-portal-brand">
            <img src="{{ asset('images/vb-logo-sidebar.svg') }}" alt="VortexOps">
            <span>Accounting · Read only</span>
        </div>
        <form method="post" action="{{ route('filament.admin.auth.logout') }}">
            @csrf
            <button class="secondary" type="submit">Sign out</button>
        </form>
    </header>
    <main class="accounting-portal vxr vx-accounting" data-vx-no-pagination>@include('accounting.report-content',['nativeAccounting'=>false])</main>
@livewireScripts
</body>
</html>
