<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AccountingReportController extends Controller
{
    /** How the Sales worksheet's calculated columns are produced. */
    /** Reference columns the worksheet hides by default (accounting-grid.js optionalColumns), left out of CSV downloads. */
    public const CSV_OMITTED = ['profit'=>['lines','missing'],'payroll'=>['run','tips']];

    public const SALES_FORMULAS = [
        'sales_revenue'=>['label'=>'Gross Rev','rule'=>'Completed earnings when Whatnot has settled the show, otherwise the estimated Whatnot net after fees. Marketplace orders use their recorded marketplace net.','pick'=>['settled','net']],
        'hours'=>['label'=>'Hours','rule'=>'Recorded show duration in minutes ÷ 60. Marketplace orders have no hours.'],
        'sales_hour'=>['label'=>'Sales/hr','rule'=>'Gross Rev ÷ Hours, for shows with a recorded duration.','ratio'=>['sales_revenue','hours',1]],
        'refunds'=>['label'=>'Refunds (signed)','rule'=>'Approved refund ledger entries attributed to the show. Shown for review; not deducted again.'],
    ];

    /** How the Payroll worksheet's calculated columns are produced. */
    public const PAYROLL_FORMULAS = [
        'compensation'=>['label'=>'Recorded pay before loan/ledger deductions','rule'=>'Recorded net payout + loan deductions + ledger deductions.','terms'=>[[1,'net'],[1,'loan'],[1,'ledger']]],
        'tips_pay'=>['label'=>'Tips','rule'=>'For a tips line, the whole recorded pay; otherwise the tips included on the payout line.'],
        'sales_pay'=>['label'=>'Sales pay','rule'=>'Recorded pay less tips, when the line is a sales split; otherwise zero.'],
        'profit_share_pay'=>['label'=>'Profit share','rule'=>'Recorded pay less tips, when the line is a profit share; otherwise zero.'],
        'other_pay'=>['label'=>'Other pay','rule'=>'Recorded pay less tips for every other compensation type (hourly, hybrid, shift share, package, adjustments and so on); otherwise zero.'],
        'net'=>['label'=>'Recorded net payout','rule'=>'The payout line\'s calculated payout on the finalized run, after loan and ledger deductions.'],
    ];

    public function show(Request $request, string $report) {
        abort_unless($request->user()->isAccounting() || ($request->user()->isAdmin() && $request->user()->canSeeBusinessFinancials()),403);
        abort_unless(in_array($report, ['sales','payroll','profit'], true), 404);
        if ($request->expectsJson()) {
            // Validate before responding; never redirect an invalid JSON report request.
            $data = $this->workbookData($request, $report);
            return response()->json($data)->header('Cache-Control', 'private, no-store');
        }
        return redirect()->route('filament.admin.pages.accounting-reports',['report'=>$report]+$request->query());
    }
    public function adminViewData(Request $request,string $report): array {
        abort_unless(\App\Filament\Pages\AccountingReports::canAccess(),403);
        return $this->respond($request,$report,false)->original->getData();
    }
    public function download(Request $request, string $report) { return $this->respond($request, $report, true); }

    public function workbookData(Request $request, string $report): array
    {
        return $this->respond($request, $report, false, true);
    }

    private function respond(Request $request, string $report, bool $download, bool $dataOnly = false)
    {
        abort_unless($request->user()->isAccounting() || ($request->user()->isAdmin() && $request->user()->canSeeBusinessFinancials()), 403);
        abort_unless(in_array($report, ['sales', 'payroll', 'profit'], true), 404);
        $businesses = $request->user()->isAccounting()
            ? $request->user()->accountingBusinesses()->orderBy('name')->pluck('name', 'businesses.id')
            : \App\Models\Business::orderBy('name')->pluck('name','id');
        $preferredBusiness = \App\Services\BusinessChannelNet::vcxId();
        $defaultBusiness = $preferredBusiness && $businesses->has($preferredBusiness) ? $preferredBusiness : $businesses->keys()->first();
        $today = now('America/Chicago');
        $validator = validator($request->query() + [
            'business' => $defaultBusiness,
            'from' => $today->copy()->startOfMonth()->toDateString(),
            'until' => $today->toDateString(),
        ], [
            'business' => ['nullable', 'integer', Rule::in($businesses->keys()->all())],
            'from' => ['required', 'date_format:Y-m-d'],
            'until' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'compare' => ['sometimes', Rule::in(['none','previous'])],
            'streamer' => ['nullable','integer','min:1'],
            'channels' => ['sometimes','array','max:100'],
            'channels.*' => ['integer','min:1'],
            'group' => ['sometimes',Rule::in(['none','streamer','timeline'])],
            'sort' => ['sometimes',Rule::in(['date','streamer','channel','title','fees','sales_revenue','tips','hours','sales_hour'])],
            'direction' => ['sometimes',Rule::in(['asc','desc'])],
        ]);
        if ($validator->fails() && $request->expectsJson()) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(
                response()->json(['message'=>'Invalid report filters.','errors'=>$validator->errors()], 422)
                    ->header('Cache-Control', 'private, no-store')
            );
        }
        $filters = $validator->validate();
        $businessId = (int) ($filters['business'] ?? 0);
        abort_if($businessId && !$businesses->has($businessId), 403);
        $rows = collect();
        $salesOptions = [];
        if ($report === 'sales') {
            $columns = ['date'=>'Date','streamer'=>'Streamer','channel'=>'Channel','title'=>'Show','fees'=>'Fees','sales_revenue'=>'Gross Rev (after Whatnot fees)','tips'=>'Tips','hours'=>'Hours','sales_hour'=>'Sales/hr','source'=>'Source','status'=>'Status','corrections'=>'Marketplace shipping/refunds/corrections','refunds'=>'Refunds (signed)'];
            if ($businessId) {
                // One representative primary host per show keeps sales from being duplicated.
                $primaryHosts = DB::table('show_streamer as ss')->join('streamers as s','s.id','=','ss.streamer_id')
                    ->where('ss.is_primary',true)->where('s.business_id',$businessId)
                    ->selectRaw('ss.show_id, MIN(s.id) as streamer_id')->groupBy('ss.show_id');
                $rows = DB::table('shows as sh')->leftJoin('whatnot_channels as c','c.id','=','sh.whatnot_channel_id')
                    ->joinSub($primaryHosts,'host','host.show_id','=','sh.id')
                    ->join('streamers as host_streamer','host_streamer.id','=','host.streamer_id')
                    ->whereDate('sh.show_date','>=',$filters['from'])->whereDate('sh.show_date','<=',$filters['until'])
                    ->where('sh.status','!=','cancelled')->where('sh.is_operational',true)
                    ->orderBy('sh.show_date')->orderBy('sh.id')
                    ->get(['sh.id as show_id','sh.show_date as date','c.id as channel_id','c.name as channel','host.streamer_id','host_streamer.name as streamer','sh.show_duration','sh.title','sh.status','sh.gross_revenue as gross','sh.whatnot_fees as fees','sh.whatnot_net as net','sh.completed_earnings as settled','sh.tips'])
                    ->map(fn ($row) => (object) ((array) $row + ['source'=>'Livestream','corrections'=>null,'refunds'=>null]));
                $refunds = DB::table('ledger_attributions as a')->join('whatnot_ledger_entries as le','le.id','=','a.whatnot_ledger_entry_id')
                    ->join('shows as sh','sh.id','=','a.show_id')
                    ->where('a.status','approved')->where('a.category','refunds')
                    ->whereDate('sh.show_date','>=',$filters['from'])->whereDate('sh.show_date','<=',$filters['until'])
                    ->whereExists(fn ($q) => $q->from('show_streamer as ss')->join('streamers as s','s.id','=','ss.streamer_id')->whereColumn('ss.show_id','sh.id')->where('ss.is_primary',true)->where('s.business_id',$businessId))
                    ->selectRaw('a.show_id, SUM(le.amount) as amount')->groupBy('a.show_id')->pluck('amount','a.show_id');
                $rows = $rows->map(function ($row) use ($refunds) {
                    $row->refunds = $refunds->get($row->show_id);
                    return $row;
                });
                $orders = DB::table('marketplace_orders as m')->leftJoin('streamers as s','s.id','=','m.streamer_id')
                    ->leftJoin('whatnot_channels as c','c.id','=','m.whatnot_channel_id')
                    ->whereNull('m.included_show_id')->where(fn($q)=>$q->where('m.house_business_id',$businessId)->orWhere(fn($q)=>$q->whereNull('m.house_business_id')->where('s.business_id',$businessId)))->whereDate('m.ordered_at','>=',$filters['from'])->whereDate('m.ordered_at','<=',$filters['until'])
                    ->get(['m.*','c.name as channel','s.name as streamer']);
                $earnings = app(\App\Services\MarketplaceEarnings::class)->forOrders($orders);
                $rows = $rows->concat($orders->map(function ($order) use ($earnings) {
                    $e = $earnings[$order->id];
                    return (object) ['date'=>substr($order->ordered_at,0,10),'source'=>$order->house_business_id ? 'Marketplace house sale' : 'Marketplace (provisional)','channel'=>$order->channel,
                        'streamer_id'=>$order->streamer_id,'streamer'=>$order->streamer,'channel_id'=>$order->whatnot_channel_id,'title'=>$order->item_name ?? $order->whatnot_order_id,'status'=>$e['state'],'gross'=>$order->subtotal,
                        'fees'=>null,'net'=>$e['net'],'settled'=>null,'tips'=>$e['tips'],'corrections'=>$e['corrections'],'refunds'=>$e['refunds']];
                }))->sortBy('date')->values();
            }
            $rows = $rows->map(function ($row) {
                $row->sales_revenue = $row->settled ?? $row->net;
                $row->hours = isset($row->show_duration) && $row->show_duration > 0 ? $row->show_duration / 60 : null;
                $row->sales_hour = $row->hours && $row->sales_revenue !== null ? $row->sales_revenue / $row->hours : null;

                return $row;
            });
            $salesOptions = [
                'streamers' => $rows->filter(fn ($row) => isset($row->streamer_id))->pluck('streamer','streamer_id')->sort(),
                'channels' => $rows->filter(fn ($row) => isset($row->channel_id))->pluck('channel','channel_id')->sort(),
            ];
            $channelIds = array_map('intval', $filters['channels'] ?? []);
            $streamerId = (int) ($filters['streamer'] ?? 0);
            $rows = $rows->filter(fn ($row) => (!$streamerId || (int) ($row->streamer_id ?? 0) === $streamerId)
                && (!$channelIds || in_array((int) ($row->channel_id ?? 0), $channelIds, true)));
            $rows = $rows->sortBy($filters['sort'] ?? 'date', SORT_REGULAR, ($filters['direction'] ?? 'asc') === 'desc')->values();
        } elseif ($report === 'profit') {
            $columns = \App\Services\AccountingProfitReport::COLUMNS;
            if ($businessId) {
                $rows = app(\App\Services\AccountingProfitReport::class)->between($businessId, $filters['from'], $filters['until']);
            }
        } else {
            $columns = ['run'=>'Pay run','from'=>'Period start','until'=>'Period end','status'=>'Run status','streamer'=>'Streamer','channel'=>'Channel','type'=>'Compensation type','line'=>'Payout ID','sales_pay'=>'Sales pay','tips_pay'=>'Tips','profit_share_pay'=>'Profit share','other_pay'=>'Other pay','compensation'=>'Recorded pay before loan/ledger deductions','tips'=>'Included tips','loan'=>'Loan deductions','ledger'=>'Ledger deductions','net'=>'Recorded net payout'];
            if ($businessId) {
                $rows = DB::table('payouts as p')->join('weekly_payout_batches as b','b.id','=','p.weekly_payout_batch_id')->join('streamers as s','s.id','=','p.streamer_id')
                    ->leftJoin('shows as sh','sh.id','=','p.show_id')->leftJoin('whatnot_channels as c','c.id','=',DB::raw('COALESCE(p.whatnot_channel_id, sh.whatnot_channel_id)'))
                    ->where('b.business_id',$businessId)->whereIn('b.status',['finalized','submitted_to_adp','paid'])
                    ->whereDate('b.week_end','>=',$filters['from'])->whereDate('b.week_end','<=',$filters['until'])
                    ->orderBy('b.week_end')->orderBy('p.id')
                    ->get(['b.id as run','b.week_start as from','b.week_end as until','b.status','s.id as streamer_id','s.name as streamer','c.name as channel','p.payout_type as type','p.id as line','p.tips_included as tips','p.loan_repayment_deducted as loan','p.ledger_charges_deducted as ledger','p.calculated_payout as net','s.member_type as member_type','sh.title as work_title','sh.show_date as work_date','p.hours_worked as recorded_hours','p.shipments_count as recorded_shipments','p.pwe_count','p.label_count'])
                    ->map(function ($row) {
                        $row->compensation = $row->net === null ? null : round((float) $row->net + (float) $row->loan + (float) $row->ledger, 2);
                        $row->tips_pay = $row->type === 'show_tips' ? $row->compensation : (float) $row->tips;
                        $remainingPay = $row->compensation === null ? null : round($row->compensation - (float) $row->tips_pay, 2);
                        $category = match ($row->type) {
                            'sales_split' => 'sales_pay',
                            'profit_share' => 'profit_share_pay',
                            default => 'other_pay',
                        };

                        foreach (['sales_pay', 'profit_share_pay', 'other_pay'] as $key) {
                            $row->$key = $key === $category ? $remainingPay : 0.0;
                        }

                        return $row;
                    });
            }
        }
        $businessProfit = $report === 'profit' && $businessId ? app(\App\Services\AccountingBusinessProfit::class)->monthly($businessId,$filters['from'],$filters['until'],$rows) : collect();
        $comparison = null;
        if (!$download && $report === 'profit' && $businessId && ($filters['compare'] ?? 'none') === 'previous') {
            $start = \Illuminate\Support\Carbon::parse($filters['from']);
            $end = \Illuminate\Support\Carbon::parse($filters['until']);
            $previousEnd = $start->copy()->subDay();
            // Full calendar months compare with the same number of preceding months.
            $previousStart = $start->day === 1 && $end->day === $end->daysInMonth
                ? $start->copy()->subMonthsNoOverflow(($end->year-$start->year)*12+$end->month-$start->month+1)
                : $previousEnd->copy()->subDays((int)$start->diffInDays($end));
            $priorRows = app(\App\Services\AccountingProfitReport::class)->between($businessId,$previousStart->toDateString(),$previousEnd->toDateString());
            $priorProfit = app(\App\Services\AccountingBusinessProfit::class)->monthly($businessId,$previousStart->toDateString(),$previousEnd->toDateString(),$priorRows);
            $comparison = ['from'=>$previousStart->toDateString(),'until'=>$previousEnd->toDateString(),'rows'=>$priorRows,'profit'=>$priorProfit];
        }
        $summary = collect();
        if ($report === 'payroll') {
            $summary = $rows->groupBy('type')->map(fn ($group, $type) => [
                'type' => $type,
                'net' => round($group->sum('net'), 2),
                'compensation' => $group->contains(fn ($row) => $row->compensation === null) ? null : round($group->sum('compensation'),2),
                'tips' => round($group->sum('tips'), 2),
                'loan' => round($group->sum('loan'), 2),
                'ledger' => round($group->sum('ledger'), 2),
            ])->values();
        }
        $expenseEditor = null;
        if (!$download && $report === 'profit' && $businessId && \App\Filament\Pages\AccountingExpenses::canAccess()) {
            $editMonth = $request->query('expense_month');
            if (is_string($editMonth) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$editMonth)) {
                $expenseEditor = ['month'=>$editMonth,'record'=>DB::table('accounting_monthly_expenses')->where('business_id',$businessId)->where('month',$editMonth.'-01')->first(),'recurring'=>DB::table('accounting_recurring_expenses')->where('business_id',$businessId)->orderByDesc('id')->get()];
            }
        }
        $headers = ['Cache-Control'=>'private, no-store'];
        if ($download) {
            abort_unless($businessId && $businesses->has($businessId),403);
            $format = $request->validate(['format'=>['sometimes', Rule::in(['csv','xlsx','pdf'])]])['format'] ?? 'csv';
            $salesTotal = $report === 'sales' ? \App\Support\AccountingSalesWorkbook::totals($rows) : null;
            $totalRow = $salesTotal === null ? null : array_map(
                fn ($key) => $key === 'date' ? 'Filtered total' : ($salesTotal[$key] ?? null),
                array_keys($columns),
            );
            if ($format !== 'csv') {
                $sections = [['title'=>ucfirst($report).' report','headings'=>array_values($columns),'rows'=>$rows->map(fn ($row) => array_map(fn ($key) => $row->$key ?? null, array_keys($columns)))->all()]];
                if ($totalRow !== null) $sections[0]['rows'][] = $totalRow;
                if ($summary->isNotEmpty()) {
                    $sections[] = ['title'=>'Payroll summary','headings'=>['Compensation type','Net pay','Pay before loan/ledger deductions','Included tips','Loan deductions','Ledger deductions'],'rows'=>$summary->map(fn ($row)=>array_values($row))->all()];
                }
                if ($businessProfit->isNotEmpty()) {
                    $sections[] = ['title'=>'Monthly reconciliation','headings'=>['Month','Bus Rev','Burden Rate','Salaries Included','Expenses Included','Other Salaries','Other Expenses','Burden Rate Balance','Profit/Loss','Payroll Before Deductions','Status'],'rows'=>$businessProfit->map(fn ($row)=>array_values((array) $row))->all()];
                }
                $metadata = [$businesses->get($businessId), $filters['from'].' through '.$filters['until']];
                if ($format === 'pdf') {
                    return \Barryvdh\DomPDF\Facade\Pdf::loadView('accounting.export',compact('sections','metadata'))->setPaper('a3','landscape')->download('accounting-'.$report.'.pdf')->withHeaders($headers);
                }
                $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
                foreach ($sections as $index => $section) {
                    $sheet = $index === 0 ? $book->getActiveSheet() : $book->createSheet();
                    $sheet->setTitle(substr($section['title'],0,31));
                    $lines = [$metadata, $section['headings'], ...$section['rows']];
                    foreach ($lines as $i => $line) {
                        foreach ($line as $j => $value) {
                            if ($value === null) continue;
                            $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($j+1).($i+1);
                            if (is_int($value) || is_float($value) || ($i >= 2 && is_string($value) && preg_match('/^-?\\d+\\.\\d+$/D',$value))) $sheet->setCellValue($cell,(float)$value);
                            else $sheet->setCellValueExplicit($cell,(string) $value,\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                        }
                    }
                    $sheet->getStyle('A2:'.$sheet->getHighestColumn().'2')->getFont()->setBold(true);
                    $sheet->freezePane('A3');
                    $sheet->getStyle('A2:'.$sheet->getHighestColumn().'2')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('EEE8F8');
                    foreach (range(1,count($section['headings'])) as $j) $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($j))->setAutoSize(true);
                }
                return response()->streamDownload(function () use ($book) {
                    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
                    $book->disconnectWorksheets();
                },'accounting-'.$report.'.xlsx',$headers + ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
            }
            // CSV carries the columns the worksheet shows by default; Excel and PDF keep every column.
            $columns = array_diff_key($columns, array_flip(self::CSV_OMITTED[$report] ?? []));
            return response()->streamDownload(function () use ($rows,$columns,$businessProfit,$summary,$totalRow) {
                $out = fopen('php://output','w');
                fputcsv($out,array_values($columns),escape:'');
                foreach ($rows as $row) {
                    fputcsv($out,array_map(function ($key) use ($row) {
                        $v = $row->$key ?? null;
                        return is_string($v) && !is_numeric($v) && preg_match('/^(?:\\s*[=+@-]|[\\t\\r\\n])/u',$v) ? "'".$v : $v;
                    },array_keys($columns)),escape:'');
                }
                if ($totalRow !== null) fputcsv($out,$totalRow,escape:'');
                if ($summary->isNotEmpty()) {
                    fputcsv($out, [], escape:'');
                    fputcsv($out, ['Compensation type','Net pay','Pay before loan/ledger deductions','Included tips','Loan deductions','Ledger deductions'], escape:'');
                    foreach ($summary as $item) {
                        fputcsv($out, array_values($item), escape:'');
                    }
                }
                if ($businessProfit->isNotEmpty()) {
                    fputcsv($out, [], escape:'');
                    fputcsv($out, ['Month','Bus Rev','Burden Rate','Salaries Included','Expenses Included','Other Salaries','Other Expenses','Burden Rate Balance','Profit/Loss','Payroll Before Deductions','Status'], escape:'');
                    foreach ($businessProfit as $item) {
                        fputcsv($out, array_values((array) $item), escape:'');
                    }
                }
                fclose($out);
            },'accounting-'.$report.'.csv',$headers + ['Content-Type'=>'text/csv; charset=UTF-8']);
        }
        if ($dataOnly) return compact('columns','rows','businessProfit','businesses','businessId','filters');
        return response()->view('accounting.reports',compact('report','businesses','businessId','filters','columns','rows','summary','businessProfit','comparison','expenseEditor','salesOptions'),200,$headers);
    }
}

