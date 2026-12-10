<?php
namespace App\Http\Controllers;
use App\Models\Business;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class AccountingExpenseController extends Controller
{
    public function show(Request $request) {
        abort_unless($request->user()->isOwner() && !$request->user()->isAccounting(),403);
        $businesses = Business::orderBy('name')->pluck('name','id');
        $rows = DB::table('accounting_monthly_expenses')->orderByDesc('month')->get();
        return response()->view('accounting.expenses',compact('businesses','rows'),200,['Cache-Control'=>'private, no-store']);
    }
    public function store(Request $request) {
        abort_unless($request->user()->isOwner() && !$request->user()->isAccounting(),403);
        $data = $request->validate([
            'business_id'=>'required|exists:businesses,id','month'=>'required|date_format:Y-m',
            'covered_salaries'=>'required_unless:mode,items|nullable|numeric|decimal:0,2|min:0|max:99999999999.99',
            'covered_expenses'=>'required_unless:mode,items|nullable|numeric|decimal:0,2|min:0|max:99999999999.99',
            'other_salaries'=>'required_unless:mode,items|nullable|numeric|decimal:0,2|min:0|max:99999999999.99',
            'other_expenses'=>'required_unless:mode,items|nullable|numeric|decimal:0,2|min:0|max:99999999999.99',
            'notes'=>'required|string|max:2000',
            'mode'=>'nullable|in:totals,items',
            'payroll_selection'=>'nullable|array',
            'payroll_selection.*'=>'in:external,covered_salaries,other_salaries',
            'items'=>'nullable|array|max:200',
            'items.*.category'=>'required_with:items|in:covered_salaries,covered_expenses,other_salaries,other_expenses',
            'items.*.description'=>'required_with:items|string|max:250',
            'items.*.amount'=>'required_with:items|numeric|decimal:0,2|min:0|max:999999999.99',
        ]);
        $selection = $data['payroll_selection'] ?? [];
        // Only clearly wage-like lines may be added to the existing share-scope report.
        $allowed = ['show_hours','hourly','pwe_labels','package','flat_rate'];
        $selection = array_intersect_key($selection,array_flip($allowed));
        $data['payroll_selection'] = $selection ? json_encode($selection,JSON_THROW_ON_ERROR) : null;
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
        DB::transaction(function () use ($key,$data,$request) {
            $before = DB::table('accounting_monthly_expenses')->where($key)->lockForUpdate()->first();
            DB::table('accounting_monthly_expenses')->upsert([$key+$data+['updated_by'=>$request->user()->id,'created_at'=>now(),'updated_at'=>now()]],['business_id','month'],[...array_keys($data),'updated_by','updated_at']);
            activity('accounting')->causedBy($request->user())->withProperties(['key'=>$key,'before'=>$before,'after'=>$data])->log('Monthly expense totals updated');
        });
        return redirect()->route('accounting.expenses.manage')->with('status','Monthly expense totals saved.');
    }
}
