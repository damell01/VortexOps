<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Workbook-style show totals with direct compensation and monthly wage reconciliation. */
final class AccountingProfitReport
{
    public const WORKBOOK_COLUMNS = [
        'gross'=>'Gross Rev','cost'=>'Product Cost','basis'=>'Net Rev','hours'=>'Hours Streamed',
        'sales_hour'=>'Hourly GMV','business'=>'Bus Rev','burden'=>'Burden Rate',
        'profit_hour'=>'Profit Per Hour','margin'=>'Net Profit Margin',
    ];

    public const COLUMNS = ['month'=>'Month','streamer'=>'Streamer'] + self::WORKBOOK_COLUMNS
        + ['lines'=>'Recorded lines','missing'=>'Incomplete lines'];

    /**
     * How each workbook figure is produced, in the order the code computes it.
     * Each additive rule lists its terms as [sign, field] so a breakdown can
     * show the inputs it combined; tests hold these rules against the rows.
     */
    public const FORMULAS = [
        'gross' => ['label'=>'Gross Rev','rule'=>'Sum of the month\'s show and marketplace lines. A show line uses completed Whatnot earnings when recorded, otherwise the estimated Whatnot net (after fees). A marketplace line uses its recorded marketplace net.'],
        'cost' => ['label'=>'Product Cost','rule'=>'Sum of the lines\' product cost: the cost recorded on the streamer\'s payout line, otherwise the show\'s approved product deduction or admin-approved streamer log cost.'],
        'burden' => ['label'=>'Burden Rate','rule'=>'Sum of the burden recorded on each line\'s payout snapshot. Profit share, hybrid and shift share lines carry the burden; other compensation types carry none.'],
        'basis' => ['label'=>'Net Rev','rule'=>'Gross Rev − Product Cost − Burden Rate, per line, then summed.','terms'=>[[1,'gross'],[-1,'cost'],[-1,'burden']]],
        'hours' => ['label'=>'Hours Streamed','rule'=>'Sum of hours recorded on each line\'s payout snapshot.'],
        'compensation' => ['label'=>'Compensation','rule'=>'Sum of direct compensation on closed payout lines (profit share, hybrid, shift share, sales split, custom formula): calculated payout + loan deduction + ledger deduction − included tips. Separate hourly and tip lines are excluded.'],
        'business' => ['label'=>'Bus Rev','rule'=>'Net Rev − Compensation.','terms'=>[[1,'basis'],[-1,'compensation']]],
        'sales_hour' => ['label'=>'Hourly GMV','rule'=>'Gross Rev ÷ Hours Streamed.','ratio'=>['gross','hours',1]],
        'lines' => ['label'=>'Recorded lines','rule'=>'Number of show and marketplace lines in this row.'],
        'missing' => ['label'=>'Incomplete lines','rule'=>'Lines missing earnings, product cost, burden, hours or closed compensation.'],
    ];

    public function between(int $businessId, string $from, string $until): Collection
    {
        $lines = $this->lines($businessId, $from, $until);
        $detail = $lines->groupBy(fn ($p) => substr($p->show_date,0,7).':'.$p->streamer_id)
            ->map(fn ($group) => $this->streamerMonth($group))
            ->sortBy(['month','streamer'])->values();
        $result = collect();
        foreach ($detail->groupBy(fn ($row) => substr($row->month,0,4)) as $year => $yearRows) {
            foreach ($yearRows->groupBy('month') as $month => $monthRows) {
                $result = $result->concat($monthRows)->push($this->summarize($monthRows, $month.' subtotal'));
            }
            $result->push($this->summarize($yearRows, $year.' selected-period total'));
        }
        return $result;
    }

    /**
     * Every show and marketplace line the workbook totals are built from, with
     * the recorded inputs behind each figure (payout snapshot, cost source,
     * direct payout lines) so a breakdown can show exactly what was used.
     */
    public function lines(int $businessId, string $from, string $until): Collection
    {
        // Revenue belongs to a show, not to each payout line. Use finalized
        // run ownership for attribution, including cross-channel shows.
        $payouts = DB::table('payouts as p')
            ->leftJoin('weekly_payout_batches as b','b.id','=','p.weekly_payout_batch_id')
            ->join('shows as sh','sh.id','=','p.show_id')
            ->whereDate('sh.show_date','>=',$from)->whereDate('sh.show_date','<=',$until)
            ->where('sh.is_operational',true)->where('sh.status','!=','cancelled')
            
            ->get(['p.*','b.business_id as run_business','b.status as run_status'])->groupBy('show_id');
        $shows = \App\Models\Show::query()->whereDate('show_date','>=',$from)->whereDate('show_date','<=',$until)
            ->whereDate('show_date','<=',now('America/Chicago')->toDateString())
            ->where('is_operational',true)->where('status','!=','cancelled')
            ->where(fn ($q)=>$q->whereIn('id',$payouts->filter(fn ($group)=>$group->contains(fn ($p)=>(int)$p->run_business === $businessId))->keys())
                ->orWhereHas('streamers',fn ($s)=>$s->where('business_id',$businessId)))
            ->with(['streamers','streamerLogEntry','latestDeductionRequest.lines','channel'])->get();
        $lines = $shows->map(function ($show) use ($payouts,$businessId) {
            $all = $payouts->get($show->id,collect());
            $primary = $show->streamers->firstWhere('pivot.is_primary',true) ?? $show->streamers->first();
            $main = $all->filter(fn ($p)=>!in_array($p->payout_type,['show_hours','show_tips','other_payment','run_adjustment','clocked_time',FulfillmentShipmentPayroll::TYPE],true));
            $primaryLines = $main->where('streamer_id',$primary?->id);
            $snapshot = $primaryLines->count() === 1 ? $primaryLines->first() : null;
            // Do not assign the full revenue to multiple businesses.
            if (!$primary) return null;
            if ($snapshot && $snapshot->run_business !== null && (int)$snapshot->run_business !== $businessId) return null;
            if ((!$snapshot || $snapshot->run_business === null) && (int)$primary->business_id !== $businessId) return null;
            $closed = ['finalized','submitted_to_adp','paid'];
            $direct = $main->filter(fn ($p)=>in_array($p->payout_type,['profit_share','hybrid','shift_share','sales_split','custom_formula'],true));
            $complete = $snapshot !== null && $main->isNotEmpty() && !$main->contains(fn ($p)=>!in_array($p->run_status,$closed,true) || $p->calculated_payout === null || (int)$p->run_business !== $businessId)
                && $show->streamers->every(fn ($s)=>$main->where('streamer_id',$s->id)->count() === 1);
            $pl = $show->profitAndLoss();
            $gross = \App\Support\ProfitShareFormula::earningsForShow($show);
            $cost = $snapshot?->product_cost ?? ($pl['cogs_recorded'] ? $pl['cogs'] : null);
            $burden = $snapshot === null ? null : (in_array($snapshot->payout_type,['profit_share','hybrid','shift_share'],true) ? $snapshot->burden_amount : 0);
            $hours = $snapshot?->hours_worked;
            // Shift share basis already subtracts wages; rebuild the workbook
            // basis before wages, which are handled by monthly expense mapping.
            $basis = $gross !== null && $cost !== null && $burden !== null ? round($gross-$cost-$burden,2) : null;
            $comp = $direct->sum(fn ($p)=>(float)$p->calculated_payout+(float)$p->loan_repayment_deducted+(float)$p->ledger_charges_deducted-(float)$p->tips_included);
            // Why a line is incomplete, from the same conditions as $complete above.
            $reasons = array_values(array_filter([
                $snapshot === null ? 'No single payout line for the primary streamer' : null,
                $main->contains(fn ($p)=>!in_array($p->run_status,$closed,true)) ? 'Payout run not finalized' : null,
                $main->contains(fn ($p)=>$p->calculated_payout === null) ? 'Payout not calculated' : null,
                $main->contains(fn ($p)=>(int)$p->run_business !== $businessId) ? 'Payout run belongs to another business' : null,
                !$show->streamers->every(fn ($s)=>$main->where('streamer_id',$s->id)->count() === 1) ? 'Each host needs exactly one payout line' : null,
                $gross === null ? 'Earnings not recorded' : null,
                $cost === null ? 'Product cost not recorded' : null,
            ]));
            $payoutLine = fn ($p) => (object)['id'=>$p->id,'streamer_id'=>$p->streamer_id,'type'=>$p->payout_type,'run'=>$p->weekly_payout_batch_id,'run_status'=>$p->run_status,
                'calculated_payout'=>$p->calculated_payout,'loan'=>(float)$p->loan_repayment_deducted,'ledger'=>(float)$p->ledger_charges_deducted,'tips'=>(float)$p->tips_included,
                'amount'=>$p->calculated_payout === null ? null : round((float)$p->calculated_payout+(float)$p->loan_repayment_deducted+(float)$p->ledger_charges_deducted-(float)$p->tips_included,2)];
            return (object)['streamer_id'=>$primary->id,'name'=>$primary->name,'show_date'=>$show->show_date->toDateString(),
                'gross_show_revenue'=>$gross,'product_cost'=>$cost,'net_revenue_basis'=>$basis,'hours_worked'=>$hours,'burden_amount'=>$burden,
                'calculated_payout'=>$complete ? $comp : null,'tips_included'=>0,'loan_repayment_deducted'=>0,'ledger_charges_deducted'=>0,
                // Recorded inputs behind the figures above; not used in any total.
                'source'=>'show','show_id'=>$show->id,'title'=>$show->title,'channel'=>$show->channel?->name,
                'gross_source'=>\App\Support\ProfitShareFormula::earningsSourceForShow($show),
                'cost_source'=>$snapshot?->product_cost !== null ? 'payout' : ($pl['cogs_recorded'] ? $pl['cogs_source'] : null),
                'cost_record_id'=>$snapshot?->product_cost !== null ? $snapshot->id : ($pl['cogs_recorded'] ? $pl['cogs_record_id'] : null),
                'snapshot'=>$snapshot === null ? null : (object)['id'=>$snapshot->id,'type'=>$snapshot->payout_type,'run'=>$snapshot->weekly_payout_batch_id,'run_status'=>$snapshot->run_status,
                    'shipments'=>$snapshot->shipments_count,'hours'=>$snapshot->hours_worked,'burden'=>$snapshot->burden_amount,'product_cost'=>$snapshot->product_cost],
                'direct'=>$direct->map($payoutLine)->values(),'excluded'=>$all->diffKeys($direct)->map($payoutLine)->values(),
                'compensation'=>$complete ? round($comp,2) : null,
                'business'=>$basis !== null && $complete ? round($basis-$comp,2) : null,
                'incomplete'=>$complete && $basis !== null && $hours !== null ? [] : ($reasons ?: ['Burden or hours not recorded'])];
        })->filter()->values();
        // Assigned marketplace orders are visible in the workbook totals as
        // incomplete until their product cost and compensation are recorded.
        $orders = DB::table('marketplace_orders as m')->leftJoin('streamers as s','s.id','=','m.streamer_id')
            ->whereNull('m.included_show_id')->where(fn($q)=>$q->where('m.house_business_id',$businessId)->orWhere(fn($q)=>$q->whereNull('m.house_business_id')->where(fn($q)=>$q->where('m.accounting_business_id',$businessId)->orWhere(fn($q)=>$q->whereNull('m.accounting_business_id')->where('s.business_id',$businessId)))))->whereDate('m.ordered_at','>=',$from)->whereDate('m.ordered_at','<=',$until)
            ->get(['m.*','s.name as streamer_name']);
        $earnings = app(MarketplaceEarnings::class)->forOrders($orders);
        foreach ($orders as $order) {
            $entry = $earnings[$order->id];
            if (in_array($entry['state'],MarketplaceEarnings::BLOCKED_STATES,true)) continue;
            $inputsMatch = (int)$order->accounting_streamer_id === (int)$order->streamer_id && (int)$order->accounting_business_id === $businessId;
            $cost = $inputsMatch ? $order->accounting_product_cost : null;
            $burden = $inputsMatch ? $order->accounting_burden : null;
            $basis = $entry['net'] !== null && $cost !== null && $burden !== null ? round($entry['net']-$cost-$burden,2) : null;
            $linked = DB::table('payouts as p')->join('weekly_payout_batches as b','b.id','=','p.weekly_payout_batch_id')
                ->where('p.marketplace_order_id',$order->id)->where('p.marketplace_component','sale')
                ->where('p.streamer_id',$order->streamer_id)->where('b.business_id',$businessId)
                ->whereIn('b.status',['finalized','submitted_to_adp','paid'])->first(['p.id','p.weekly_payout_batch_id','p.calculated_payout','p.loan_repayment_deducted','p.ledger_charges_deducted','p.tips_included']);
            $comp = $order->house_business_id ? 0.0 : ($linked && $linked->calculated_payout !== null
                ? round((float)$linked->calculated_payout+(float)$linked->loan_repayment_deducted+(float)$linked->ledger_charges_deducted-(float)$linked->tips_included,2)
                : null);
            $lines->push((object)['streamer_id'=>$order->streamer_id,'name'=>$order->house_business_id ? 'House sales' : $order->streamer_name,
                'show_date'=>substr($order->ordered_at,0,10),'gross_show_revenue'=>$entry['net'],
                'product_cost'=>$cost,'net_revenue_basis'=>$basis,'hours_worked'=>0,'burden_amount'=>$burden,
                'calculated_payout'=>$comp,'tips_included'=>0,'loan_repayment_deducted'=>0,'ledger_charges_deducted'=>0,
                // Recorded inputs behind the figures above; not used in any total.
                'source'=>$order->house_business_id ? 'house' : 'marketplace','order_id'=>$order->id,'title'=>$order->item_name ?? $order->whatnot_order_id,
                'channel'=>null,'gross_source'=>'marketplace_'.$entry['state'],'cost_source'=>$inputsMatch && $cost !== null ? 'marketplace_inputs' : null,'cost_record_id'=>$order->id,
                'snapshot'=>null,'direct'=>collect($linked ? [(object)['id'=>$linked->id,'streamer_id'=>$order->streamer_id,'type'=>'marketplace sale','run'=>$linked->weekly_payout_batch_id,'run_status'=>null,
                    'calculated_payout'=>$linked->calculated_payout,'loan'=>(float)$linked->loan_repayment_deducted,'ledger'=>(float)$linked->ledger_charges_deducted,'tips'=>(float)$linked->tips_included,'amount'=>$comp]] : []),
                'excluded'=>collect(),'compensation'=>$comp,'business'=>$basis !== null && $comp !== null ? round($basis-$comp,2) : null,
                'incomplete'=>array_values(array_filter([$entry['net'] === null ? 'Marketplace earnings not recorded' : null,!$inputsMatch || $cost === null ? 'Marketplace product cost not recorded for this business' : null,
                    $burden === null ? 'Marketplace burden not recorded' : null,$comp === null ? 'Marketplace payout not finalized' : null]))]);
        }
        return $lines;
    }

    /** One workbook row: a streamer's lines for one month. */
    public function streamerMonth(Collection $group): object
    {
        // Hybrid main lines include hourly compensation; treat the entire main
        // line as direct compensation, not as a second salary expense.
        // Separate show_hours and show_tips lines remain outside this report.
        $valid = $group->filter(fn ($p) => $p->gross_show_revenue !== null && $p->calculated_payout !== null && $p->net_revenue_basis !== null && $p->product_cost !== null && $p->burden_amount !== null && $p->hours_worked !== null);
        $known = fn ($key) => $group->every(fn ($p)=>$p->$key !== null) ? round($group->sum($key),2) : null;
        $gross = $known('gross_show_revenue');
        $hours = $known('hours_worked');
        $basis = $known('net_revenue_basis');
        $complete = $valid->count() === $group->count();
        $compensation = $group->every(fn($p)=>$p->calculated_payout !== null)
            ? $group->sum(fn($p)=>(float)$p->calculated_payout+(float)$p->loan_repayment_deducted+(float)$p->ledger_charges_deducted-(float)$p->tips_included) : null;
        $business = $basis !== null && $compensation !== null ? round($basis - $compensation,2) : null;
        return (object) [
            'month'=>substr($group->first()->show_date,0,7),'streamer'=>$group->first()->name,'streamer_id'=>$group->first()->streamer_id,
            'gross'=>$gross,'cost'=>$known('product_cost'),'basis'=>$basis,'hours'=>$hours,
            'business'=>$business,'burden'=>$known('burden_amount'),'compensation'=>$compensation === null ? null : round($compensation,2),
            'sales_hour'=>$gross !== null && $hours > 0 ? round($gross/$hours,2) : null,
            'profit_hour'=>$basis !== null && $hours > 0 ? round($basis/$hours,2) : null,
            'margin'=>$basis !== null && $gross > 0 ? round(100*$basis/$gross,2) : null,
            'lines'=>$group->count(),'missing'=>$group->count()-$valid->count(),
        ];
    }

    /** Totals for a set of workbook rows, as the subtotal and period total rows. */
    public function summarize(Collection $rows, string $period): object
    {
        $complete = $rows->sum('missing') === 0;
        $out = ['month'=>$period,'streamer'=>'Total'];
        foreach (['gross','cost','basis','hours','business','burden','compensation'] as $key) {
            $out[$key] = $rows->every(fn($r)=>$r->$key !== null) ? round($rows->sum($key),2) : null;
        }
        $out['sales_hour'] = $out['gross'] !== null && $out['hours'] > 0 ? round($out['gross']/$out['hours'],2) : null;
        $out['profit_hour'] = $out['basis'] !== null && $out['hours'] > 0 ? round($out['basis']/$out['hours'],2) : null;
        $out['margin'] = $out['basis'] !== null && $out['gross'] > 0 ? round(100*$out['basis']/$out['gross'],2) : null;
        $out['lines'] = $rows->sum('lines');
        $out['missing'] = $rows->sum('missing');
        return (object) $out;
    }
}
