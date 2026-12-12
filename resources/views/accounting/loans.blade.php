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
    <main class="accounting-portal">
        <nav class="accounting-tabs" aria-label="Accounting reports">
            @foreach(['profit'=>'Totals / Profit','sales'=>'Sales','payroll'=>'Payroll'] as $tab=>$label)
                <a href="{{ route('accounting.reports',['report'=>$tab,'business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']]) }}">{{ $label }}</a>
            @endforeach
            <a aria-current="page" href="{{ route('accounting.loans',['business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until']]) }}">Loans</a>
        </nav>
        @include('accounting.report-heading', ['report' => 'loans', 'headingLevel' => 'h1'])
        <p>Balances and business assignments are current. The dates filter recorded payments only.</p>

        @if ($errors->any())
            <ul class="errors" role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        @if ($businesses->isEmpty())
            <p>No businesses are assigned to your Accounting account. Contact the owner for access.</p>
        @else
            <form class="filters" method="get" action="{{ route('accounting.loans') }}">
                <label>Business
                    <select name="business" required>
                        @foreach ($businesses as $id => $name)
                            <option value="{{ $id }}" @selected($businessId === (int) $id)>{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Payment date from
                    <input type="date" name="from" value="{{ $filters['from'] }}" required>
                </label>
                <label>Payment date through
                    <input type="date" name="until" value="{{ $filters['until'] }}" required>
                </label>
                <button type="submit">Apply filters</button>
                <div class="accounting-export-actions" role="group" aria-label="Export loan report">
                    @foreach(['csv'=>'CSV','xlsx'=>'Excel','pdf'=>'PDF'] as $format=>$label)
                        <button class="secondary" type="submit" formaction="{{ route('accounting.loans.download') }}" name="format" value="{{ $format }}">{{ $label }}</button>
                    @endforeach
                </div>
            </form>

            @include('accounting.activity-overview',['report'=>'loans'])
            @if ($rows->isEmpty())
                <p>No loans found for the selected business.</p>
            @else
                <p>A balance difference flags a discrepancy between the stored balance and recorded lifetime payments.</p>
                <div class="table" role="region" aria-label="Loan results" tabindex="0">
                    <table>
                        <thead><tr>
                            @foreach ($columns as $heading)
                                <th scope="col">{{ $heading }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    @foreach ($columns as $key => $heading)
                                        <td @class(['amount' => $loop->index >= 5])>{{ $key === 'current_status' ? str($row[$key])->replace('_', ' ')->headline() : ($loop->index>=5 ? \App\Support\AccountingDisplay::money($row[$key] ?? null) : ($row[$key] ?? '—')) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </main>
</body>
</html>
