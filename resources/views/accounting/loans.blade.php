<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Loan report · VortexOps</title>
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
        thead { background: #eee8f8; }
        .amount { text-align: right; font-variant-numeric: tabular-nums; }
        .errors { color: #8b1930; }
        @include('accounting.report-heading-styles')
        .accounting-tabs{display:flex;gap:6px;flex-wrap:wrap;border-bottom:1px solid #dcd6e6;margin-bottom:8px}.accounting-tabs a{padding:8px 12px;color:#452178;text-decoration:none}.accounting-tabs a[aria-current=page]{border-bottom:3px solid #6941b5;font-weight:650}.accounting-export-actions{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto}.filters{gap:10px;padding:10px;background:white;border:1px solid #dcd6e6;border-radius:8px;margin-bottom:12px}th,td{padding:8px 10px;font-size:13px}thead th{position:sticky;top:0;background:#eee8f8}main{padding-top:12px}header{padding-block:10px}
    @include('accounting.overview-styles')
@include('accounting.mockup-styles')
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
    <main class="accounting-portal vxr vx-accounting">
        @include('accounting.native-loans',['report'=>'loans','nativeAccounting'=>false])
    </main>
@livewireScripts
</body>
</html>
