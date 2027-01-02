<?php
namespace App\Services;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
final class AccountingBusinessProfit
{
    /** How each monthly reconciliation figure in monthly() is produced; additive rules list their terms. */
    public const FORMULAS = [
        'business_revenue'=>['label'=>'Business revenue','rule'=>'The month\'s Bus Rev subtotal on the Totals / Profit worksheet (Net Rev − direct compensation).'],
        'burden'=>['label'=>'Burden collected','rule'=>'The month\'s Burden Rate subtotal on the Totals / Profit worksheet.'],
        'covered_salaries'=>['label'=>'Salaries included','rule'=>'Salaries Included entered for the month, plus active recurring entries in that category, plus finalized payroll lines whose pay type is mapped to Salaries Included in the month\'s expense settings, including weekly burden allowances automatically (pay before loan and ledger deductions, less tips). Shown for full months only.'],
        'other_salaries'=>['label'=>'Other salaries','rule'=>'Other Salaries entered for the month, plus active recurring entries in that category, plus finalized payroll lines whose pay type is mapped to Other Salaries. Shown for full months only.'],
        'covered_expenses'=>['label'=>'Expenses included','rule'=>'Expenses Included entered for the month (itemized or as a total), plus active recurring entries in that category. Shown for full months only.'],
        'other_expenses'=>['label'=>'Other expenses','rule'=>'Other Expenses entered for the month (itemized or as a total), plus active recurring entries in that category. Shown for full months only.'],
        'burden_balance'=>['label'=>'Burden balance','rule'=>'Burden collected − Salaries included − Expenses included. Needs a full month, recorded expenses and finalized, classified payroll.','terms'=>[[1,'burden'],[-1,'covered_salaries'],[-1,'covered_expenses']]],
        'inventory_promotion'=>['label'=>'Promotions','rule'=>'Units removed for promotions × recorded unit cost, rounded per removal.'],
        'inventory_donation'=>['label'=>'Donations','rule'=>'Units donated × recorded unit cost, rounded per removal.'],
        'profit'=>['label'=>'Profit / Loss','rule'=>'Business revenue + Burden balance − Other salaries − Other expenses − Promotions − Donations, once every input for the month is complete.','terms'=>[[1,'business_revenue'],[1,'burden_balance'],[-1,'other_salaries'],[-1,'other_expenses'],[-1,'inventory_promotion'],[-1,'inventory_donation']]],
        'recorded_compensation'=>['label'=>'Recorded compensation','rule'=>'All finalized payroll for the business with a pay period ending in the month: calculated payout + loan deduction + ledger deduction. For reference; not deducted again.'],
    ];

    public function monthly(int $businessId,string $from,string $until,Collection $rows): Collection
    {
        $allocations = AccountingAllocations::rows($businessId, $from, $until)->groupBy(fn ($r) => substr($r['date'], 0, 7));
        $expenses = DB::table('accounting_monthly_expenses')->where('business_id',$businessId)->whereBetween('month',[substr($from,0,7).'-01',substr($until,0,7).'-01'])->get()->keyBy(fn($r)=>substr($r->month,0,7));
        $recurring = DB::table('accounting_recurring_expenses')->where('business_id',$businessId)
            ->where('starts_on','<=',substr($until,0,7).'-01')
            ->where(fn($q)=>$q->whereNull('ends_before')->orWhere('ends_before','>',substr($from,0,7).'-01'))->get();
        // Finalized wages are exposed separately until the owner reconciles manual salary entries.
        // Date convention matches the accounting payroll report (pay period end).
        $payroll = DB::table('payouts as p')->join('weekly_payout_batches as b','b.id','=','p.weekly_payout_batch_id')
            ->where('b.business_id',$businessId)
            ->whereDate('b.week_end','>=',$from)->whereDate('b.week_end','<=',$until)
            ->get(['b.week_end','b.status as run_status','p.payout_type','p.calculated_payout','p.loan_repayment_deducted','p.ledger_charges_deducted','p.tips_included'])
            ->groupBy(fn ($p)=>substr($p->week_end,0,7));
        $result = collect();
        $cursor = Carbon::parse($from)->startOfMonth();
        $end = Carbon::parse($until);
        while ($cursor->lte($end)) {
            $month = $cursor->format('Y-m');
            $costs = AccountingAllocations::totals($allocations->get($month, collect()));
            $subtotal = $rows->firstWhere('month',$month.' subtotal');
            $expense = $expenses->get($month);
            if ($expense) {
                $expense = clone $expense;
                foreach ($recurring as $schedule) {
                    if ($schedule->starts_on <= $month.'-01' && ($schedule->ends_before === null || $schedule->ends_before > $month.'-01')) {
                        $category = $schedule->category;
                        if (in_array($category,['covered_salaries','other_salaries','covered_expenses','other_expenses'],true)) $expense->$category = (float)$expense->$category + (float)$schedule->amount;
                    }
                }
            }
            $fullMonth = $from <= $cursor->toDateString() && $until >= $cursor->copy()->endOfMonth()->toDateString();
            $ready = $fullMonth && $expense && $subtotal && $subtotal->business !== null && $subtotal->burden !== null;
            $allPay = $payroll->get($month,collect());
            $pay = $allPay->filter(fn ($p)=>in_array($p->run_status,['finalized','submitted_to_adp','paid'],true));
            $pending = $allPay->contains(fn ($p)=>!in_array($p->run_status,['finalized','submitted_to_adp','paid'],true));
            $payComplete = !$pay->contains(fn ($p)=>$p->calculated_payout === null);
            $recordedCompensation = $payComplete ? round($pay->sum(fn ($p)=>(float)$p->calculated_payout+(float)$p->loan_repayment_deducted+(float)$p->ledger_charges_deducted),2) : null;
            $selection = json_decode($expense?->payroll_selection ?? '{}',true) ?: [];
            // A weekly burden allowance returns a collected burden to the member.
            // It is always a covered salary offset, never an optional mapping.
            // Override even a stale/imported selection so it cannot be excluded or counted twice.
            $selection['weekly_burden_allowance'] = 'covered_salaries';
            $selected = $pay->filter(fn ($p)=>in_array($selection[$p->payout_type] ?? '', ['covered_salaries','other_salaries'],true));
            $covered = $expense?->covered_salaries;
            $other = $expense?->other_salaries;
            $selectedComplete = !$selected->contains(fn ($p)=>$p->calculated_payout === null);
            if ($expense && $selectedComplete) {
                foreach ($selected as $line) {
                    $amount = (float)$line->calculated_payout + (float)$line->loan_repayment_deducted + (float)$line->ledger_charges_deducted - (float)$line->tips_included;
                    if ($selection[$line->payout_type] === 'covered_salaries') $covered += $amount;
                    else $other += $amount;
                }
            }
            $unclassified = $pay->contains(fn ($p)=>!in_array($p->payout_type,['profit_share','hybrid','shift_share','sales_split','custom_formula','show_tips'],true) && !array_key_exists($p->payout_type,$selection));
            $ready = $ready && !in_array(null, $costs, true) && $selectedComplete && !$pending && !$unclassified && $payComplete;
            $balance = $fullMonth && $expense && $selectedComplete && $subtotal?->burden !== null && !$pending && !$unclassified && $payComplete ? round($subtotal->burden - $covered - $expense->covered_expenses,2) : null;
            $result->push((object)[...$costs,'month'=>$month,'business_revenue'=>$subtotal?->business,'burden'=>$subtotal?->burden,
                'covered_salaries'=>$fullMonth && $selectedComplete ? $covered : null,'covered_expenses'=>$fullMonth ? $expense?->covered_expenses : null,
                'other_salaries'=>$fullMonth && $selectedComplete ? $other : null,'other_expenses'=>$fullMonth ? $expense?->other_expenses : null,
                'burden_balance'=>$balance,'profit'=>$ready ? round($subtotal->business+$balance-$other-$expense->other_expenses-array_sum($costs),2) : null,
                'recorded_compensation'=>$recordedCompensation,'status'=>!$fullMonth ? 'Partial month' : (!$expense ? 'Expenses missing' : ($pending ? 'Payroll pending' : ($unclassified ? 'Payroll classification missing' : (!$ready ? 'Financial inputs incomplete' : 'Recorded inputs complete'))))]);
            $cursor->addMonth();
        }
        foreach ($result->groupBy(fn ($r) => substr($r->month,0,4)) as $year => $months) {
            $complete = $months->every(fn ($r) => $r->profit !== null);
            $total = ['month'=>$year.' selected-period total'];
            foreach (['business_revenue','burden','covered_salaries','covered_expenses','other_salaries','other_expenses','inventory_promotion','inventory_donation','burden_balance','profit','recorded_compensation'] as $key) {
                // Each column has its own completeness requirement; missing expenses must not hide known revenue.
                $total[$key] = $months->every(fn ($m) => $m->$key !== null) ? round($months->sum($key),2) : null;
            }
            $total['recorded_compensation'] = $months->contains(fn ($m)=>$m->recorded_compensation === null) ? null : round($months->sum('recorded_compensation'),2);
            $total['status'] = $complete ? 'Recorded inputs complete' : 'Incomplete selected period';
            $result->push((object) $total);
        }
        return $result;
    }
}
