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
            'covered_salaries'=>'required|numeric|min:0|max:99999999999.99',
            'covered_expenses'=>'required|numeric|min:0|max:99999999999.99',
            'other_salaries'=>'required|numeric|min:0|max:99999999999.99',
            'other_expenses'=>'required|numeric|min:0|max:99999999999.99',
            'notes'=>'required|string|max:2000',
        ]);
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
