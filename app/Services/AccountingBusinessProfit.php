<?php
namespace App\Services;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
final class AccountingBusinessProfit
{
    public function monthly(int $businessId,string $from,string $until,Collection $rows): Collection
    {
        $expenses = DB::table('accounting_monthly_expenses')->where('business_id',$businessId)->whereBetween('month',[substr($from,0,7).'-01',substr($until,0,7).'-01'])->get()->keyBy(fn($r)=>substr($r->month,0,7));
        $result = collect();
        $cursor = Carbon::parse($from)->startOfMonth();
        $end = Carbon::parse($until);
        while ($cursor->lte($end)) {
            $month = $cursor->format('Y-m');
            $subtotal = $rows->firstWhere('month',$month.' subtotal');
            $expense = $expenses->get($month);
            $fullMonth = $from <= $cursor->toDateString() && $until >= $cursor->copy()->endOfMonth()->toDateString();
            $ready = $fullMonth && $expense && $subtotal && $subtotal->business !== null && $subtotal->burden !== null;
            $balance = $ready ? round($subtotal->burden - $expense->covered_salaries - $expense->covered_expenses,2) : null;
            $result->push((object)['month'=>$month,'business_revenue'=>$subtotal?->business,'burden'=>$subtotal?->burden,
                'covered_salaries'=>$fullMonth ? $expense?->covered_salaries : null,'covered_expenses'=>$fullMonth ? $expense?->covered_expenses : null,
                'other_salaries'=>$fullMonth ? $expense?->other_salaries : null,'other_expenses'=>$fullMonth ? $expense?->other_expenses : null,
                'burden_balance'=>$balance,'profit'=>$ready ? round($subtotal->business+$balance-$expense->other_salaries-$expense->other_expenses,2) : null,
                'status'=>!$fullMonth ? 'Partial month' : (!$expense ? 'Expenses missing' : (!$ready ? 'Share data missing' : 'Profit-share scope only'))]);
            $cursor->addMonth();
        }
        foreach ($result->groupBy(fn ($r) => substr($r->month,0,4)) as $year => $months) {
            $complete = $months->every(fn ($r) => $r->profit !== null);
            $total = ['month'=>$year.' selected-period total'];
            foreach (['business_revenue','burden','covered_salaries','covered_expenses','other_salaries','other_expenses','burden_balance','profit'] as $key) {
                $total[$key] = $complete ? round($months->sum($key),2) : null;
            }
            $total['status'] = $complete ? 'Profit-share scope only' : 'Incomplete selected period';
            $result->push((object) $total);
        }
        return $result;
    }
}
