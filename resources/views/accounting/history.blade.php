<section class="accounting-history" aria-label="Historical accounting workbook">
    <style>
        .accounting-history{display:grid;gap:12px;min-width:0}
        .accounting-history .history-heading,.accounting-history .history-tools{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
        .accounting-history .history-heading h2{font-size:22px;margin:0;font-weight:750}
        .accounting-history .history-note{color:var(--report-muted);font-size:13px;margin:0}
        .accounting-history .history-upload{display:flex;flex-wrap:wrap;align-items:end;gap:10px;padding:12px;border:1px solid var(--report-border);border-radius:10px;background:var(--report-panel)}
        .accounting-history .history-upload label{font-size:12px}
        .accounting-history .history-tabs{display:flex;gap:6px;overflow-x:auto;flex-wrap:nowrap;padding:0 0 8px}
        .accounting-history .history-tabs a,.accounting-history .history-link{padding:7px 12px;border:1px solid var(--report-border);border-radius:7px;background:var(--report-panel);text-decoration:none;white-space:nowrap;font-weight:600}
        .accounting-history .history-tabs a[aria-current=page]{color:white;background:#6820bd;border-color:#6820bd}
        .accounting-history .history-sheet{max-width:100%;overflow:auto;border:1px solid var(--report-border);border-radius:9px;background:var(--report-panel);max-height:70vh}
        .accounting-history .history-sheet table{width:max-content;min-width:100%;border-collapse:separate;border-spacing:0}
        .accounting-history .history-sheet :is(th,td){font-size:12px;padding:6px 9px;border-right:1px solid var(--report-border);border-bottom:1px solid var(--report-border);white-space:pre-wrap;min-width:100px;max-width:360px;vertical-align:top}
        .accounting-history .history-sheet thead th{position:sticky;top:0;background:#32164f;color:white;z-index:2;text-align:center}
        .accounting-history .history-sheet tbody th{position:sticky;left:0;background:var(--report-tint);font-weight:600;text-align:center;min-width:42px;z-index:1}
        .accounting-history .history-sheet thead th:first-child{position:sticky;left:0;z-index:3;min-width:42px}
        .accounting-history .history-sheet tbody tr:nth-child(even){background:var(--report-tint)}
        .accounting-history .history-paging{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
        .accounting-history .history-feedback{padding:10px;border-radius:8px;background:var(--report-tint)}
    </style>
    <div class="history-heading"><div><h2>Historical workbook</h2><p class="history-note">Original worksheets and saved values. These are reference records, not additional live accounting transactions.</p></div><a class="history-link" href="{{ route('filament.admin.pages.accounting-reports',['business'=>$businessId,'report'=>'profit']) }}">Live accounting reports</a></div>
    @if($businesses->isEmpty())
        <p>No businesses are assigned to your account.</p>
    @else
        <form method="get" action="{{ route('filament.admin.pages.accounting-reports') }}" class="history-tools">
            <input type="hidden" name="history" value="1">
            <label>Business <select name="business" onchange="this.form.submit()">@foreach($businesses as $id=>$name)<option value="{{ $id }}" @selected($businessId==$id)>{{ $name }}</option>@endforeach</select></label>
            <button type="submit">Open workbook</button>
        </form>
        @if(session('history_status')) <p class="history-feedback" role="status">{{ session('history_status') }}</p> @endif
        @if($errors->any()) <ul role="alert" class="history-feedback">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul> @endif
        @if(auth()->user()->isOwner() && !auth()->user()->isAccounting())
            <form class="history-upload" method="post" action="{{ route('accounting.history.store') }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="business" value="{{ $businessId }}">
                <label>{{ $archive['metadata'] ? 'Upload a newer snapshot' : 'Upload historical spreadsheet' }}
                    <input name="workbook" type="file" accept=".xlsx" required>
                </label>
                <button type="submit">Upload workbook</button>
            </form>
        @endif
        @if(!$archive['metadata'])
            <p class="history-note">No historical workbook has been uploaded for this business.</p>
        @else
            <div class="history-tools"><strong>{{ $archive['metadata']['name'] }}</strong><span class="history-note">{{ count($archive['metadata']['sheets']) }} worksheets · Uploaded {{ \Illuminate\Support\Carbon::parse($archive['metadata']['uploaded_at'])->timezone('America/Chicago')->format('M j, Y') }}</span></div>
            <nav class="history-tabs" aria-label="Historical worksheets" style="align-items:center;gap:6px;flex-wrap:nowrap">
                @foreach($archive['metadata']['sheets'] as $info)
                    <a href="{{ route('filament.admin.pages.accounting-reports',['history'=>1,'business'=>$businessId,'sheet'=>$info['worksheetName']]) }}" @if($archive['sheet']===$info['worksheetName']) aria-current="page" @endif>{{ $info['worksheetName'] }}</a>
                @endforeach
            </nav>
            <div class="history-tools">
                <h3 class="font-semibold">{{ $archive['sheet'] }}</h3>
                <div class="history-paging">
                    @if($archive['page']>1)<a class="history-link" href="{{ request()->fullUrlWithQuery(['archive_page'=>$archive['page']-1,'sheet'=>$archive['sheet']]) }}">Previous</a>@endif
                    <span>Page {{ $archive['page'] }} of {{ $archive['lastPage'] }}</span>
                    @if($archive['page']<$archive['lastPage'])<a class="history-link" href="{{ request()->fullUrlWithQuery(['archive_page'=>$archive['page']+1,'sheet'=>$archive['sheet']]) }}">Next</a>@endif
                </div>
            </div>
            <div class="history-sheet" tabindex="0" role="region" aria-label="{{ $archive['sheet'] }} worksheet">
                <table><thead><tr><th scope="col">#</th>@foreach($archive['columns'] as $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead>
                    <tbody>@foreach($archive['rows'] as $row)<tr><th scope="row">{{ $row['number'] }}</th>@foreach($row['values'] as $value)<td>{{ $value }}</td>@endforeach</tr>@endforeach</tbody>
                </table>
            </div>
            <p class="history-note">The workbook's first three rows repeat on each page. Calculated cells show only saved results; formulas are not run inside VortexOps.</p>
        @endif
    @endif
</section>
