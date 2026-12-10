<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Historical profit-share snapshot totals, not a general ledger or full P&L. */
final class AccountingProfitReport
{
    public const COLUMNS = [
        'month'=>'Month','streamer'=>'Streamer','gross'=>'Gross revenue after Whatnot fees',
        'cost'=>'Product cost','basis'=>'Net revenue after burden','hours'=>'Hours streamed',
        'business'=>'Business revenue after recorded direct compensation','burden'=>'Burden collected',
        'sales_hour'=>'Sales per hour','profit_hour'=>'Profit per hour before share','margin'=>'Margin before share (%)',
        'lines'=>'Recorded lines','missing'=>'Incomplete lines',
    ];

    public function between(int $businessId, string $from, string $until): Collection
    {
        $lines = DB::table('payouts as p')
            ->join('weekly_payout_batches as b','b.id','=','p.weekly_payout_batch_id')
            ->join('streamers as s','s.id','=','p.streamer_id')
            ->join('shows as sh','sh.id','=','p.show_id')
            ->where('b.business_id',$businessId)
            ->whereIn('b.status',['finalized','submitted_to_adp','paid'])
            ->whereIn('p.payout_type',['profit_share','hybrid'])
            ->whereDate('sh.show_date','>=',$from)->whereDate('sh.show_date','<=',$until)
            ->get(['p.streamer_id','p.show_id','p.payout_type','s.name','sh.show_date','p.gross_show_revenue','p.product_cost','p.net_revenue_basis','p.hours_worked','p.burden_amount','p.calculated_payout','p.tips_included','p.loan_repayment_deducted','p.ledger_charges_deducted']);
        $detail = $lines->groupBy(fn ($p) => substr($p->show_date,0,7).':'.$p->streamer_id)
            ->map(function ($group) {
                // Hybrid main lines include hourly compensation; treat the entire main
                // line as direct compensation, not as a second salary expense.
                // Separate show_hours and show_tips lines remain outside this report.
                $valid = $group->filter(fn ($p) => $p->gross_show_revenue !== null && $p->calculated_payout !== null && $p->net_revenue_basis !== null && $p->product_cost !== null && $p->burden_amount !== null && $p->hours_worked !== null);
                $gross = (float) $valid->sum('gross_show_revenue');
                $hours = (float) $valid->sum('hours_worked');
                $basis = (float) $valid->sum('net_revenue_basis');
                $share = $valid->sum(fn ($p) => (float) $p->calculated_payout + (float) $p->loan_repayment_deducted + (float) $p->ledger_charges_deducted - (float) $p->tips_included);
                $business = $basis - $share;
                $complete = $valid->count() === $group->count();
                return (object) [
                    'month'=>substr($group->first()->show_date,0,7),'streamer'=>$group->first()->name,
                    'gross'=>$complete ? round($gross,2) : null,'cost'=>$complete ? round($valid->sum('product_cost'),2) : null,
                    'basis'=>$complete ? round($basis,2) : null,'hours'=>$complete ? round($hours,2) : null,
                    'business'=>$complete ? round($business,2) : null,'burden'=>$complete ? round($valid->sum('burden_amount'),2) : null,
                    'sales_hour'=>$complete && $hours > 0 ? round($gross/$hours,2) : null,
                    'profit_hour'=>$complete && $hours > 0 ? round($basis/$hours,2) : null,
                    'margin'=>$complete && $gross > 0 ? round(100*$basis/$gross,2) : null,
                    'lines'=>$group->count(),'missing'=>$group->count()-$valid->count(),
                ];
            })->sortBy(['month','streamer'])->values();
        $summarize = function (Collection $rows, string $period): object {
            $complete = $rows->sum('missing') === 0;
            $out = ['month'=>$period,'streamer'=>'Total'];
            foreach (['gross','cost','basis','hours','business','burden'] as $key) {
                $out[$key] = $complete ? round($rows->sum($key),2) : null;
            }
            $out['sales_hour'] = $complete && $out['hours'] > 0 ? round($out['gross']/$out['hours'],2) : null;
            $out['profit_hour'] = $complete && $out['hours'] > 0 ? round($out['basis']/$out['hours'],2) : null;
            $out['margin'] = $complete && $out['gross'] > 0 ? round(100*$out['basis']/$out['gross'],2) : null;
            $out['lines'] = $rows->sum('lines');
            $out['missing'] = $rows->sum('missing');
            return (object) $out;
        };
        $result = collect();
        foreach ($detail->groupBy(fn ($row) => substr($row->month,0,4)) as $year => $yearRows) {
            foreach ($yearRows->groupBy('month') as $month => $monthRows) {
                $result = $result->concat($monthRows)->push($summarize($monthRows, $month.' subtotal'));
            }
            $result->push($summarize($yearRows, $year.' selected-period total'));
        }
        return $result;
    }
}
