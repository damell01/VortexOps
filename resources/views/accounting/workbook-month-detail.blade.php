@php
    $workbookColumns = \App\Services\AccountingProfitReport::WORKBOOK_COLUMNS;
    $monthGroups = $rows->filter(fn($row)=>preg_match('/^\d{4}-\d{2}$/',$row->month))->groupBy('month');
    $formatWorkbookValue = fn($value,$key)=>$value===null?'—':($key==='margin'?number_format($value,2).'%':($key==='hours'?number_format($value,2):'$'.number_format($value,2)));
@endphp
<section class="accounting-workbook-months" aria-label="Monthly streamer worksheets">
    <div class="accounting-detail-heading"><h2>Monthly streamer breakdown</h2><span>{{ $monthGroups->count() }} months</span></div>
    <nav class="workbook-month-index" aria-label="Jump to month">
        @foreach($monthGroups as $month=>$group)
            <a href="#workbook-{{ $month }}">{{ \Illuminate\Support\Carbon::parse($month.'-01')->format('M Y') }}</a>
        @endforeach
    </nav>
    @foreach($monthGroups as $month=>$group)
        @php($subtotal = $rows->firstWhere('month',$month.' subtotal'))
        <section class="workbook-panel workbook-month-sheet" id="workbook-{{ $month }}">
            <div class="workbook-month-title">
                <h3>{{ \Illuminate\Support\Carbon::parse($month.'-01')->format('F Y') }}</h3>
                <span>{{ $group->count() }} streamer / house rows</span>
                @if($nativeAccounting && auth()->user()->isOwner() && !auth()->user()->isAccounting())
                    <a href="{{ request()->fullUrlWithQuery(['business'=>$businessId,'expense_month'=>$month]) }}#expense-editor">Edit monthly expenses</a>
                @endif
            </div>
            <div class="table workbook-table" role="region" aria-label="{{ $month }} streamer worksheet" tabindex="0">
                <table>
                    <thead><tr><th scope="col">Streams / Team</th>@foreach($workbookColumns as $label)<th scope="col">{{ $label }}</th>@endforeach<th scope="col">Incomplete lines</th></tr></thead>
                    <tbody>
                        @foreach($group as $row)
                            <tr><th scope="row">{{ $row->streamer }}</th>@foreach($workbookColumns as $key=>$label)<td class="amount">{{ $formatWorkbookValue($row->$key,$key) }}</td>@endforeach<td class="amount">{{ $row->missing }}</td></tr>
                        @endforeach
                        @if($subtotal)
                            <tr class="subtotal"><th scope="row">Total</th>@foreach($workbookColumns as $key=>$label)<td class="amount">{{ $formatWorkbookValue($subtotal->$key,$key) }}</td>@endforeach<td class="amount">{{ $subtotal->missing }}</td></tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach
</section>
