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
</style>
</head>
<body>
    <header>
        <strong>VortexOps Accounting</strong>
        <form method="post" action="{{ route('filament.admin.auth.logout') }}">
            @csrf
            <button class="secondary" type="submit">Sign out</button>
        </form>
    </header>
    <main>@include('accounting.report-content',['nativeAccounting'=>false])</main>
</body>
</html>
