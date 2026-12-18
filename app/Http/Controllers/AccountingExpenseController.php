<?php
namespace App\Http\Controllers;
use App\Models\Business;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class AccountingExpenseController extends Controller
{
    public function show(Request $request) {
        abort_unless(\App\Filament\Pages\AccountingExpenses::canAccess(),403);
        return redirect()->route('filament.admin.pages.accounting-expenses',$request->query());
    }
    public function adminViewData(Request $request): array {
        abort_unless(\App\Filament\Pages\AccountingExpenses::canAccess(),403);
        $businesses = Business::orderBy('name')->pluck('name','id');
        $rows = DB::table('accounting_monthly_expenses')->orderByDesc('month')->get();
        $edit = $rows->first(fn ($r)=>(string)$r->business_id === (string)$request->query('business') && substr($r->month,0,7) === $request->query('month'));
        return compact('businesses','rows','edit');
    }
    public function recurring(Request $request) {
        abort_unless(\App\Filament\Pages\AccountingExpenses::canAccess(),403);
        $data = $request->validate([
            'business_id'=>'required|exists:businesses,id','month'=>'required|date_format:Y-m',
            'action'=>'nullable|in:stop,restart,edit','schedule_id'=>'nullable|integer','description'=>'required_without:schedule_id|nullable|string|max:250',
            'category'=>'required_without:schedule_id|nullable|in:covered_salaries,other_salaries,covered_expenses,other_expenses',
            'amount'=>'required_without:schedule_id|nullable|numeric|decimal:0,2|min:0|max:99999999999.99',
        ]);
        DB::transaction(function () use ($data,$request) {
            $month = $data['month'].'-01';
            if (!empty($data['schedule_id'])) {
                $row = DB::table('accounting_recurring_expenses')->where('business_id',$data['business_id'])->where('id',$data['schedule_id'])->lockForUpdate()->first();
                abort_unless($row,404);
                $action = $data['action'] ?? 'stop';
                abort_if($month < $row->starts_on,422);
                if ($action === 'restart') {
                    abort_if($row->ends_before === null || $month < $row->ends_before,422);
                    DB::table('accounting_recurring_expenses')->insert(['business_id'=>$row->business_id,'description'=>$row->description,'category'=>$row->category,'amount'=>$row->amount,'starts_on'=>$month,'created_at'=>now(),'updated_at'=>now()]);
                } else {
                    abort_if($row->ends_before !== null,422);
                    if ($action === 'edit') {
                        $changes = $request->validate(['description'=>'required|string|max:250','category'=>'required|in:covered_salaries,other_salaries,covered_expenses,other_expenses','amount'=>'required|numeric|decimal:0,2|min:0|max:99999999999.99']);
                        DB::table('accounting_recurring_expenses')->insert($changes+['business_id'=>$row->business_id,'starts_on'=>$month,'created_at'=>now(),'updated_at'=>now()]);
                    }
                    DB::table('accounting_recurring_expenses')->where('id',$row->id)->update(['ends_before'=>$month,'updated_at'=>now()]);
                }
                activity('accounting')->causedBy($request->user())->withProperties(['schedule_id'=>$row->id,'effective_month'=>$month,'before'=>$row,'changes'=>$data])->log('Recurring expense '.$action);
            } else {
                $id = DB::table('accounting_recurring_expenses')->insertGetId(['business_id'=>$data['business_id'],'description'=>$data['description'],'category'=>$data['category'],'amount'=>$data['amount'],'starts_on'=>$month,'created_at'=>now(),'updated_at'=>now()]);
                activity('accounting')->causedBy($request->user())->withProperties(['schedule_id'=>$id,'schedule'=>$data])->log('Recurring expense created');
            }
        });
        if ($request->expectsJson()) return response()->json(['message'=>'Recurring expense updated.']);
        return back()->with('status','Recurring expense updated.');
    }
    /** Spreadsheet expense categories, as the monthly record stores them. */
    public const CATEGORIES = ['covered_salaries'=>'Salaries Included','covered_expenses'=>'Expenses Included','other_salaries'=>'Other Salaries','other_expenses'=>'Other Expenses'];

    /**
     * Quick entry: one labelled expense added to a month. The month's existing entries,
     * payroll mapping and notes are kept, and the whole month is saved through store(),
     * so validation, totals and the audit log are the same as the full editor.
     */
    public function add(Request $request) {
        abort_unless(\App\Filament\Pages\AccountingExpenses::canAccess(),403);
        $entry = $request->validateWithBag('quick',[
            'business_id'=>'required|exists:businesses,id','month'=>'required|date_format:Y-m',
            'category'=>'required|in:'.implode(',',array_keys(self::CATEGORIES)),
            'description'=>'required|string|max:250',
            'amount'=>'required|numeric|decimal:0,2|min:0|max:999999999.99',
            'note'=>'nullable|string|max:500',
        ]);
        $record = DB::table('accounting_monthly_expenses')->where('business_id',$entry['business_id'])->where('month',$entry['month'].'-01')->first();
        $items = json_decode($record?->items ?? '[]',true) ?? [];
        if ($record && $record->items === null) {
            // Same conversion the full editor applies to a month saved as totals.
            foreach (['covered_salaries','other_salaries','covered_expenses','other_expenses'] as $key) {
                if ((float) ($record->$key ?? 0) !== 0.0) $items[] = ['category'=>$key,'description'=>self::CATEGORIES[$key].' (previously recorded total)','amount'=>$record->$key];
            }
        }
        $items[] = ['category'=>$entry['category'],'description'=>$entry['description'],'amount'=>$entry['amount']];
        $notes = trim(($record?->notes ?? '')."\n".($entry['note'] ?? '')) ?: 'Expense added from the Expenses page';
        $this->store($request->duplicate([],[
            'business_id'=>$entry['business_id'],'month'=>$entry['month'],'mode'=>'items','items'=>$items,
            'notes'=>mb_substr($notes,0,2000),'payroll_selection'=>json_decode($record?->payroll_selection ?? '{}',true) ?: [],
        ]));
        $label = \Illuminate\Support\Carbon::createFromFormat('!Y-m',$entry['month'])->format('F Y');
        if ($request->expectsJson()) return response()->json(['message'=>"Expense added to {$label}."]);
        return redirect()->route('filament.admin.pages.accounting-expenses',['business'=>$entry['business_id'],'month'=>$entry['month']])
            ->with('status',"Expense added to {$label}.");
    }
    public function store(Request $request) {
        abort_unless(\App\Filament\Pages\AccountingExpenses::canAccess(),403);
        $data = $request->validate([
            'business_id'=>'required|exists:businesses,id','month'=>'required|date_format:Y-m',
            'covered_salaries'=>'required_unless:mode,items|nullable|numeric|decimal:0,2|min:0|max:99999999999.99',
            'covered_expenses'=>'required_unless:mode,items|nullable|numeric|decimal:0,2|min:0|max:99999999999.99',
            'other_salaries'=>'required_unless:mode,items|nullable|numeric|decimal:0,2|min:0|max:99999999999.99',
            'other_expenses'=>'required_unless:mode,items|nullable|numeric|decimal:0,2|min:0|max:99999999999.99',
            'notes'=>'required|string|max:2000',
            'mode'=>'nullable|in:totals,items',
            'repeat_through'=>'nullable|date_format:Y-m|after_or_equal:month',
            'payroll_selection'=>'nullable|array',
            'payroll_selection.*'=>'nullable|in:external,covered_salaries,other_salaries',
            'items'=>'nullable|array|max:200',
            'items.*.category'=>'required_with:items|in:covered_salaries,covered_expenses,other_salaries,other_expenses',
            'items.*.description'=>'required_with:items|string|max:250',
            'items.*.amount'=>'required_with:items|numeric|decimal:0,2|min:0|max:999999999.99',
        ]);
        $selection = $data['payroll_selection'] ?? [];
        // Only clearly wage-like lines may be added to the existing share-scope report.
        $allowed = ['show_hours','hourly','pwe_labels','package','flat_rate','run_adjustment','clocked_time',\App\Services\FulfillmentShipmentPayroll::TYPE];
        $selection = array_filter(array_intersect_key($selection,array_flip($allowed)), fn ($value) => $value !== null && $value !== '');
        $data['payroll_selection'] = $selection ? json_encode($selection,JSON_THROW_ON_ERROR) : null;
        $through = $data['repeat_through'] ?? $data['month'];
        unset($data['repeat_through']);
        $start = \Illuminate\Support\Carbon::createFromFormat('!Y-m',$data['month']);
        $end = \Illuminate\Support\Carbon::createFromFormat('!Y-m',$through);
        if ($end->gt($start->copy()->addMonths(23))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['repeat_through'=>'Choose at most 24 months.']);
        }
        $mode = $data['mode'] ?? 'totals';
        $items = $data['items'] ?? [];
        unset($data['mode'],$data['items']);
        if ($mode === 'items') {
            foreach (['covered_salaries','covered_expenses','other_salaries','other_expenses'] as $category) {
                $data[$category] = collect($items)->where('category',$category)->sum(fn($item)=>(int) round($item['amount']*100))/100;
            }
        }
        $data['items'] = $mode === 'items' ? json_encode(array_values($items),JSON_THROW_ON_ERROR) : null;
        $key = ['business_id'=>$data['business_id'],'month'=>$data['month'].'-01'];
        unset($data['business_id'],$data['month']);
        DB::transaction(function () use ($key,$data,$request,$start,$end) {
            $before = DB::table('accounting_monthly_expenses')->where($key)->lockForUpdate()->first();
            DB::table('accounting_monthly_expenses')->upsert([$key+$data+['updated_by'=>$request->user()->id,'created_at'=>now(),'updated_at'=>now()]],['business_id','month'],[...array_keys($data),'updated_by','updated_at']);
            activity('accounting')->causedBy($request->user())->withProperties(['key'=>$key,'before'=>$before,'after'=>$data])->log('Monthly expense totals updated');
            // Recurrence creates reviewable monthly records, never overwrites existing months.
            for ($cursor=$start->copy()->addMonth();$cursor->lte($end);$cursor->addMonth()) {
                $next = ['business_id'=>$key['business_id'],'month'=>$cursor->toDateString()];
                $inserted = DB::table('accounting_monthly_expenses')->insertOrIgnore($next+$data+['updated_by'=>$request->user()->id,'created_at'=>now(),'updated_at'=>now()]);
                if ($inserted) activity('accounting')->causedBy($request->user())->withProperties(['key'=>$next,'after'=>$data])->log('Recurring monthly expense totals created');
            }
        });
        if ($request->expectsJson()) return response()->json(['message'=>'Monthly expenses saved.']);
        if ($request->boolean('return_to_report')) {
            $params = ['report'=>'profit','business'=>$key['business_id']];
            $return = validator($request->only(['return_from','return_until','return_view','return_compare']),[
                'return_from'=>'required|date_format:Y-m-d','return_until'=>'required|date_format:Y-m-d|after_or_equal:return_from',
                'return_view'=>'nullable|in:dashboard,table','return_compare'=>'nullable|in:none,previous',
            ]);
            if (!$return->fails()) {
                foreach ($return->validated() as $field=>$value) $params[substr($field,7)] = $value;
            }
            return redirect()->route('filament.admin.pages.accounting-reports',$params)->with('status','Monthly expense totals saved.');
        }
        return redirect()->route('filament.admin.pages.accounting-expenses')->with('status','Monthly expense totals saved.');
    }
}
