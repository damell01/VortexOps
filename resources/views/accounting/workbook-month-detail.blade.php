@php
    $workbookColumns = \App\Services\AccountingProfitReport::WORKBOOK_COLUMNS;
    $detailGroups = $rows->filter(fn($row)=>preg_match('/^\d{4}-\d{2}$/',$row->month))->groupBy('month');
    $monthGroups = $businessProfit->filter(fn($row)=>preg_match('/^\d{4}-\d{2}$/',$row->month))->mapWithKeys(fn($row)=>[$row->month=>$detailGroups->get($row->month,collect())]);
    $monthRecords = \Illuminate\Support\Facades\DB::table('accounting_monthly_expenses')->where('business_id',$businessId)->whereIn('month',$monthGroups->keys()->map(fn($m)=>$m.'-01'))->get()->keyBy(fn($r)=>substr($r->month,0,7));
    $schedules = \Illuminate\Support\Facades\DB::table('accounting_recurring_expenses')->where('business_id',$businessId)->get();
    $payrollByMonth = \Illuminate\Support\Facades\DB::table('payouts as p')->join('weekly_payout_batches as b','b.id','=','p.weekly_payout_batch_id')->leftJoin('streamers as s','s.id','=','p.streamer_id')
        ->where('b.business_id',$businessId)->whereIn('b.status',['finalized','submitted_to_adp','paid'])->whereDate('b.week_end','>=',$filters['from'])->whereDate('b.week_end','<=',$filters['until'])
        ->get(['b.week_end','s.name','p.streamer_id','p.payout_type','p.calculated_payout','p.loan_repayment_deducted','p.ledger_charges_deducted','p.tips_included'])->groupBy(fn($r)=>substr($r->week_end,0,7));

    $formatWorkbookValue = fn($value,$key)=>$value===null?'—':($key==='margin'?number_format($value,2).'%':($key==='hours'?number_format($value,2):\App\Support\AccountingDisplay::money($value)));
@endphp
<section class="accounting-workbook-months" aria-label="Monthly streamer worksheets">
    <div class="accounting-detail-heading"><h2>Monthly streamer breakdown</h2><span>{{ $monthGroups->count() }} months</span></div>
    <nav class="workbook-month-index" aria-label="Jump to month">
        @foreach($monthGroups as $month=>$group)
            <a href="#workbook-{{ $month }}">{{ \Illuminate\Support\Carbon::parse($month.'-01')->format('M Y') }}</a>
        @endforeach
    </nav>
    @foreach($monthGroups as $month=>$group)
        @php
$subtotal = $rows->firstWhere('month',$month.' subtotal');
@endphp
        <section class="workbook-panel workbook-month-sheet" id="workbook-{{ $month }}">
            <div class="workbook-month-title">
                <h3>{{ \Illuminate\Support\Carbon::parse($month.'-01')->format('F Y') }}</h3>
                <span>{{ $group->count() }} streamer / house rows</span>
                @if($nativeAccounting && auth()->user()->isOwner() && !auth()->user()->isAccounting())
                    <a href="{{ request()->fullUrlWithQuery(['business'=>$businessId,'expense_month'=>$month]) }}#expense-editor">Edit monthly expenses</a>
                @endif
            </div>
            <div class="workbook-month-grid"><div class="table workbook-table" role="region" aria-label="{{ $month }} streamer worksheet" tabindex="0">
                <table>
                    <thead><tr><th scope="col">Streams / Team</th>@foreach($workbookColumns as $label)<th scope="col">{{ $label }}</th>@endforeach<th scope="col">Incomplete lines</th></tr></thead>
                    <tbody>
                        @if($group->isEmpty())<tr><td colspan="{{ count($workbookColumns)+2 }}">No recorded streamer activity</td></tr>@endif
                        @foreach($group as $row)
                            <tr><th scope="row">{{ $row->streamer }}</th>@foreach($workbookColumns as $key=>$label)<td class="amount">{{ $formatWorkbookValue($row->$key,$key) }}</td>@endforeach<td class="amount">{{ $row->missing }}</td></tr>
                        @endforeach
                        @if($subtotal)
                            <tr class="subtotal"><th scope="row">Total</th>@foreach($workbookColumns as $key=>$label)<td class="amount">{{ $formatWorkbookValue($subtotal->$key,$key) }}</td>@endforeach<td class="amount">{{ $subtotal->missing }}</td></tr>
                        @endif
                    </tbody>
                </table>
            </div>
            @include('accounting.workbook-month-costs',['expenseRecord'=>$monthRecords->get($month),'monthPay'=>$payrollByMonth->get($month,collect()),'monthSchedules'=>$schedules->filter(fn($r)=>$r->starts_on<=$month.'-01' && ($r->ends_before===null || $r->ends_before>$month.'-01')),'monthProfit'=>$businessProfit->firstWhere('month',$month)])
            </div>
        </section>
    @endforeach
</section>
