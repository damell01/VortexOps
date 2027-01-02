<?php

namespace App\Http\Controllers;

use App\Filament\Pages\AccountingReports;
use App\Services\AccountingLoanReport;
use App\Services\AccountingProfitReport;
use App\Models\StreamerLoan;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use App\Services\AccountingAllocations;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AccountingWorkbookController extends Controller
{
    private const TABS = ['profit'=>'Totals and Profit','sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loans','expenses'=>'Expenses','refunds'=>'Refunds and Shipping','fulfillment'=>'Fulfillment','streamer'=>'Streamer detail','allocations'=>'Promotions & Donations'];

    /** The workbook's own ratio columns on Totals / Profit, computed in project(). */
    public const PROFIT_RATIOS = [
        'profit_hour'=>['label'=>'Profit Per Hour','rule'=>'Bus Rev ÷ Hours Streamed, as in the workbook.','ratio'=>['business','hours',1]],
        'margin'=>['label'=>'Net Profit Margin','rule'=>'Bus Rev ÷ Gross Rev × 100, as in the workbook.','ratio'=>['business','gross',100]],
    ];

    /** Formula descriptions for a worksheet, taken from the code that computes its columns. */
    public static function formulas(string $sheet): array
    {
        return match ($sheet) {
            'profit' => self::PROFIT_RATIOS + AccountingProfitReport::FORMULAS,
            'sales' => AccountingReportController::SALES_FORMULAS,
            'payroll', 'fulfillment' => AccountingReportController::PAYROLL_FORMULAS,
            'expenses' => \App\Services\AccountingBusinessProfit::FORMULAS,
            'loans' => AccountingLoanReport::FORMULAS,
            'refunds' => ['amount'=>['label'=>'Signed amount','rule'=>'The ledger entry amount as Whatnot recorded it; refunds are negative. Shown for review, not deducted again.']],
            default => [],
        };
    }

    public function __invoke(Request $request, string $sheet)
    {
        $user = $request->user();
        abort_unless($user->isAccounting() || AccountingReports::canAccess(), 403);
        $businesses = $user->isAccounting() ? $user->accountingBusinesses() : \App\Models\Business::query();
        $filters = $request->validate([
            'business'=>['required','integer',Rule::in($businesses->pluck('businesses.id')->all())],
            'from'=>['required','date_format:Y-m-d'],
            'until'=>['required','date_format:Y-m-d','after_or_equal:from'],
        ]);
        $business = $businesses->where('businesses.id',$filters['business'])->firstOrFail();
        $request = $request->duplicate($filters);
        $headers = ['Cache-Control'=>'private, no-store'];
        $profit = null;
        $load = function ($key) use ($request, $filters, &$profit) {
            if ($key === 'allocations') {
                return ['columns'=>['date'=>'Date','category'=>'Category','item'=>'Item','location'=>'Location','quantity'=>'Units','unit_cost'=>'Unit cost','amount'=>'Cost','comment'=>'Allocation details'],
                    'rows'=>AccountingAllocations::rows((int)$filters['business'],$filters['from'],$filters['until'])];
            }
            if ($key === 'streamer') return $this->streamerLines($filters);
            if ($key === 'refunds') return self::refunds((int)$filters['business'],$filters);
            if ($key === 'loans') {
                $rows = app(AccountingLoanReport::class)->between($filters['from'],$filters['until'],(int)$filters['business']);
                return self::loans($rows,$filters);
            }
            $reports = app(AccountingReportController::class);
            if (in_array($key,['profit','expenses'],true)) {
                $data = $profit ??= $reports->workbookData($request,'profit');
            } else {
                $data = $reports->workbookData($request,$key==='fulfillment'?'payroll':$key);
            }
            if ($key==='fulfillment') $data['rows'] = $data['rows']->filter(fn($row)=>$row->member_type==='fulfillment');
            $result = self::project($key==='fulfillment'?'payroll':$key,$data['columns'],$data['rows'],$data['businessProfit']);
            if ($key === 'expenses') {
                $result['items'] = $this->expenseItems((int)$filters['business'],$result['rows']);
            }
            if (in_array($key, ['expenses','sales'], true)) {
                $result = self::withAllocations($result, $key, $filters);
            }
            return $result;
        };
        if ($sheet !== 'xlsx') {
            $result = $load($sheet);
            $result['filterOptions'] = self::filterOptions((int) $filters['business']);
            $result['formulas'] = self::formulas($sheet);
            return response()->json($result,200,$headers);
        }

        $book = new Spreadsheet();
        foreach (self::TABS as $key=>$title) {
            $tab = $key === 'profit' ? $book->getActiveSheet() : $book->createSheet();
            $tab->setTitle($title);
            $data = $load($key);
            $tab->setCellValueExplicit('A1',$business->name.' · '.$filters['from'].' – '.$filters['until'],DataType::TYPE_STRING);
            $tab->fromArray(array_values($data['columns']),null,'A2');
            $tab->freezePane('B3');
            $last = Coordinate::stringFromColumnIndex(count($data['columns']));
            $tab->getStyle("A2:{$last}2")->getFont()->setBold(true);
            $tab->setAutoFilter("A2:{$last}".max(2,count($data['rows'])+2));
            foreach (array_keys($data['columns']) as $i=>$field) {
                $col = Coordinate::stringFromColumnIndex($i+1);
                $tab->getColumnDimension($col)->setWidth(max(18,strlen($data['columns'][$field])+3));
                $text = in_array($field,explode(' ','streamer channel source type title status label month date created_date current_status from until run line loan_id member_type work_title work_date order_id transaction_type category item location comment'),true);
                $format = match($field) {
                    'margin'=>'0.00"%"','unit_cost'=>'"$"#,##0.0000','hours','recorded_hours','quantity'=>'0.00','lines','missing','shows','shipments','recorded_shipments','pwe_count','label_count'=>'0',default=>'"$"#,##0.00;[Red]("$"#,##0.00)',
                };
                if (!$text && count($data['rows'])) $tab->getStyle($col.'3:'.$col.(count($data['rows'])+2))->getNumberFormat()->setFormatCode($format);
                foreach ($data['rows'] as $j=>$row) {
                    $value = data_get($row,$field);
                    if ($value === null) continue;
                    $tab->setCellValueExplicit($col.($j+3),$text ? (string)$value : (float)$value,$text ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
            }
        }
        return response()->streamDownload(fn()=>(new Xlsx($book))->save('php://output'),'Accounting-'.$filters['until'].'.xlsx',
            $headers+['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** Only project workbook fields. Payout snapshots and audit metadata stay server-side. */
    public static function withAllocations(array $result, string $sheet, array $filters): array
    {
        $rows = AccountingAllocations::rows((int)$filters['business'], $filters['from'], $filters['until']);
        $result['allocations'] = AccountingAllocations::totals($rows);
        if ($sheet === 'expenses') {
            foreach ($rows as $row) {
                $result['items'][substr($row['date'], 0, 7)][] = [
                    'category'=>array_search($row['category'], \App\Services\InventoryService::ALLOCATIONS, true),
                    'description'=>implode(' · ', array_filter([$row['date'], $row['category'], $row['quantity'].' × '.$row['item'], $row['location'], $row['comment'], $row['amount'] === null ? 'Missing cost' : null])),
                    'amount'=>$row['amount'],
                ];
            }
        }
        return $result;
    }

    private function streamerLines(array $filters): array
    {
        $columns = [
            'date'=>'Date', 'streamer'=>'Streamer', 'title'=>'Show / work', 'channel'=>'Channel',
            'source'=>'Source', 'gross'=>'Gross Rev', 'hours'=>'Hours', 'shipments'=>'Shipments',
            'cost'=>'Product cost', 'burden'=>'Burden', 'basis'=>'Net revenue',
            'compensation'=>'Compensation', 'business'=>'Business revenue', 'status'=>'Status',
        ];
        $rows = app(AccountingProfitReport::class)
            ->lines((int) $filters['business'], $filters['from'], $filters['until'])
            ->filter(fn ($line) => $line->streamer_id !== null)
            ->sortBy('show_date')->values()->map(fn ($line) => [
                'date'=>$line->show_date, 'streamer_id'=>$line->streamer_id, 'streamer'=>$line->name,
                'title'=>$line->title, 'channel'=>$line->channel, 'source'=>$line->source,
                'gross'=>$line->gross_show_revenue, 'hours'=>$line->hours_worked,
                'shipments'=>$line->snapshot?->shipments, 'cost'=>$line->product_cost,
                'burden'=>$line->burden_amount, 'basis'=>$line->net_revenue_basis,
                'compensation'=>$line->compensation, 'business'=>$line->business,
                'status'=>$line->incomplete ? 'Incomplete' : 'Complete',
            ]);

        return compact('columns', 'rows');
    }

    /** Approved refund and shipping ledger entries scoped to the recorded business, never guessed by channel. */
    public static function refunds(int $business, array $filters, ?int $streamerId = null): array
    {
        $columns = ['date'=>'Date','order_id'=>'Order ID','channel'=>'Channel','streamer'=>'Streamer',
            'category'=>'Category','transaction_type'=>'Transaction','amount'=>'Signed amount'];
        $rows = \Illuminate\Support\Facades\DB::table('ledger_attributions as a')
            ->join('whatnot_ledger_entries as le','le.id','=','a.whatnot_ledger_entry_id')
            ->leftJoin('streamers as s','s.id','=','a.streamer_id')
            ->leftJoin('whatnot_channels as c','c.id','=','le.whatnot_channel_id')
            ->where('a.business_id',$business)->where('a.status','approved')
            ->whereIn('a.category',['refunds','shipping'])
            ->when($streamerId !== null, fn ($q) => $q->where('a.streamer_id', $streamerId))
            ->whereBetween('le.created_date',[
                \Illuminate\Support\Carbon::parse($filters['from'],'America/Chicago')->startOfDay()->utc(),
                \Illuminate\Support\Carbon::parse($filters['until'],'America/Chicago')->endOfDay()->utc(),
            ])
            ->orderBy('le.created_date')->orderBy('le.id')
            ->get(['le.created_date as date','le.whatnot_order_id as order_id','c.name as channel','s.name as streamer',
                'a.category','le.transaction_type','le.amount'])
            ->map(function ($row) {
                $row->date = \Illuminate\Support\Carbon::parse($row->date,'UTC')->timezone('America/Chicago')->toDateString();
                return (array)$row;
            })->values();
        return compact('columns','rows');
    }

    public static function filterOptions(int $business): array
    {
        $people = \App\Models\Streamer::query()->where('business_id', $business)->orderBy('name')->get(['id', 'name']);
        return [
            'people' => $people->toArray(),
            'streamer' => $people->pluck('name')->unique()->values()->all(),
        ];
    }

    public static function loans($rows, array $filters): array
    {
        $columns = AccountingLoanReportController::COLUMNS;
        $payments = StreamerLoan::whereIn('id',$rows->pluck('loan_id'))->with(['payments'=>fn($q) => $q
            ->whereDate('payment_date','>=',$filters['from'])->whereDate('payment_date','<=',$filters['until'])
            ->orderBy('payment_date')])->get()->mapWithKeys(fn($loan)=>[$loan->id=>$loan->payments->map(fn($p)=>[
                'date'=>substr((string)$p->payment_date,0,10),'source'=>$p->source,'amount'=>$p->amount,
            ])->values()]);
        return compact('columns','rows','payments');
    }

    private function expenseItems(int $business, $months): array
    {
        $records = \Illuminate\Support\Facades\DB::table('accounting_monthly_expenses')
            ->where('business_id',$business)->whereIn('month',$months->map(fn($m)=>$m['month'].'-01'))->get()->keyBy(fn($record)=>substr($record->month,0,7));
        $schedules = \Illuminate\Support\Facades\DB::table('accounting_recurring_expenses')->where('business_id',$business)->get();
        $result = [];
        foreach ($months as $row) {
            $month = $row['month'];
            $record = $records->get($month);
            $monthStart = $month.'-01';
            foreach (json_decode($record?->items ?? '[]',true) ?: [] as $item) {
                $result[$month][] = ['category'=>$item['category'],'description'=>$item['description'],'amount'=>$item['amount']];
            }
            foreach ($schedules as $schedule) {
                if ($schedule->starts_on <= $monthStart && (!$schedule->ends_before || $schedule->ends_before > $monthStart)) {
                    $result[$month][] = ['category'=>$schedule->category,'description'=>$schedule->description.' (recurring)','amount'=>$schedule->amount];
                }
            }
        }
        return $result;
    }

    public static function project($key,$columns,$rows,$monthly): array
    {
        if ($key==='expenses') {
            $columns = ['month'=>'Month','business_revenue'=>'Business revenue','burden'=>'Burden collected','covered_salaries'=>'Salaries included',
                'other_salaries'=>'Other salaries','covered_expenses'=>'Expenses included','other_expenses'=>'Other expenses','inventory_promotion'=>'Promotions','inventory_donation'=>'Donations',
                'burden_balance'=>'Burden balance','profit'=>'Profit / Loss','recorded_compensation'=>'Recorded compensation','status'=>'Status'];
            $rows = $monthly->filter(fn($r)=>strlen($r->month)===7);
        }
        if ($key==='profit') {
            $rows = $rows->reject(fn($r)=>$r->streamer==='Total');
        }
        if ($key==='payroll') {
            $columns += ['member_type'=>'Worker type','work_date'=>'Work date','work_title'=>'Show / work description',
                'recorded_hours'=>'Recorded hours','recorded_shipments'=>'Recorded shipments','pwe_count'=>'PWE count','label_count'=>'Label count'];
        }
        if ($key==='sales') {
            $columns = ['date'=>'Date','streamer'=>'Streamer','channel'=>'Channel','title'=>'Show','shows'=>'Shows','gross'=>'Whatnot gross',
                'fees'=>'Fees','net'=>'Estimated net','settled'=>'Completed earnings','sales_revenue'=>'Gross Rev']+$columns;
        }
        $rows = $rows->map(function ($row) use ($key,$columns) {
            $values = array_intersect_key((array)$row,$columns);
            if (in_array($key, ['sales', 'payroll'], true)) $values['streamer_id'] = $row->streamer_id ?? null;
            if ($key==='sales') $values['shows'] = isset($row->show_id) ? 1 : 0;
            if ($key==='profit') {
                // December workbook I/J columns use business revenue after profit share.
                $values['profit_hour'] = $row->business !== null && $row->hours > 0 ? round($row->business/$row->hours,2) : null;
                $values['margin'] = $row->business !== null && $row->gross > 0 ? round(100*$row->business/$row->gross,2) : null;
                // Not columns: inputs for the formula breakdown and the streamer record link.
                $values['compensation'] = $row->compensation ?? null;
                $values['streamer_id'] = $row->streamer_id ?? null;
            }
            return $values;
        })->values();
        $result = compact('columns','rows');
        if ($key === 'profit') {
            $result['reconciliation'] = $monthly->filter(fn ($row) => strlen($row->month) === 7)->values();
        }
        return $result;
    }
}
