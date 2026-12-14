@php
    $mode = $filters['group'] ?? 'none';
    $levels = match ($mode) {
        'streamer' => ['streamer'],
        'timeline' => ['streamer','month','week','day'],
        default => [],
    };
    $headings = $levels === []
        ? ['date'=>'Date','streamer'=>'Streamer','channel'=>'Channel','title'=>'Show','fees'=>'Fees','sales_revenue'=>'Gross Rev','tips'=>'Tips','hours'=>'Hours','sales_hour'=>'Sales/hr']
        : ['title'=>'Streamer / Date / Show','shows'=>'Shows','fees'=>'Fees','sales_revenue'=>'Gross Rev','tips'=>'Tips','hours'=>'Hours','sales_hour'=>'Sales/hr'];
    $records = \App\Support\AccountingSalesWorkbook::groups($rows,$levels);
    $totals = \App\Support\AccountingSalesWorkbook::totals($rows);
    $format = fn ($value,$key) => $value === null ? '—' : match ($key) {
        'hours' => number_format($value,2),
        'shows' => number_format($value),
        default => \App\Support\AccountingDisplay::money($value),
    };
    $rowNumber = 1;
@endphp
<section class="accounting-sheet" aria-label="Sales workbook" x-data="{ expanded: {} }">
    @if($levels !== [])
        <div class="accounting-sheet-actions">
            <button type="button" @click="$el.closest('.accounting-sheet').querySelectorAll('[data-sheet-group]').forEach(row => expanded[row.dataset.sheetGroup] = true)">Expand all</button>
            <button type="button" @click="expanded={}">Collapse all</button>
        </div>
    @endif
    <div class="accounting-sheet-scroll" role="region" aria-label="Scrollable sales worksheet" tabindex="0">
        <table>
            <thead>
                <tr class="accounting-sheet-letters"><td></td>@foreach($headings as $name)<td aria-hidden="true">{{ chr(65+$loop->index) }}</td>@endforeach</tr>
                <tr><td class="accounting-sheet-index" aria-hidden="true">1</td>
                @foreach($headings as $key=>$name)
                    @php
                        $sortable = $mode === 'none';
                        $sorted = ($filters['sort'] ?? 'date') === $key;
                    @endphp
                    <th scope="col" @if($sortable && $sorted) aria-sort="{{ ($filters['direction']??'asc')==='asc' ? 'ascending' : 'descending' }}" @endif>
                        @if($sortable)
                            <a href="{{ request()->fullUrlWithQuery(['sort'=>$key,'direction'=>$sorted && ($filters['direction']??'asc')==='asc'?'desc':'asc']) }}">{{ $name }} <span aria-hidden="true">{{ $sorted ? (($filters['direction']??'asc')==='asc'?'↑':'↓') : '⌄' }}</span></a>
                        @else
                            {{ $name }}
                        @endif
                    </th>
                @endforeach
                </tr>
            </thead>
            <tbody>
                @include('accounting.sales-workbook-rows',['nodes'=>$records,'parents'=>[],'depth'=>0,'prefix'=>'sales'])
                @if($records === [])<tr><td colspan="{{ count($headings)+1 }}">No sales match these filters.</td></tr>@endif
            </tbody>
            <tfoot>
                <tr><th scope="row" colspan="{{ $mode === 'none' ? 5 : 2 }}">Filtered total</th>
                    @foreach(array_keys($headings) as $key)
                        @if(array_key_exists($key,$totals))<td>{{ $format($totals[$key],$key) }}</td>@endif
                    @endforeach
                </tr>
            </tfoot>
        </table>
    </div>
</section>
