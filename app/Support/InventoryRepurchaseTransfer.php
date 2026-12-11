<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\Show;
use App\Models\Payout;
use App\Models\WeeklyPayoutBatch;

final class InventoryRepurchaseTransfer
{
    public const IDS = 'inventory_repurchase_streamer_ids';
    public const LABEL = 'inventory_repurchase_account_label';

    public static function ids(): array
    {
        $ids = json_decode((string) Setting::get(self::IDS, '[]'), true);
        return is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids)))) : [];
    }

    public static function forRun(WeeklyPayoutBatch $run): ?array
    {
        if (!in_array($run->kind,[null,'wages'],true) || !($ids = self::ids())) return null;
        $runLines = $run->payouts()->whereIn('streamer_id',$ids)->get();
        if ($runLines->isEmpty()) return null;
        $showIds = $runLines->pluck('show_id')->filter()->unique()->values();
        if ($showIds->isEmpty()) return null;
        $shows = Show::whereIn('id',$showIds)->with(['streamers','streamerLogEntry','latestDeductionRequest.lines'])->get();
        $lines = Payout::whereIn('show_id',$showIds)->with('batch')
            ->whereNotIn('payout_type',[...PayRunSchedules::TIP_TYPES,'other_payment','run_adjustment'])->get()->groupBy('show_id');
        $problems = [];
        $net = $cost = $wages = $share = $other = 0.0;
        $included = 0;
        foreach ($shows as $show) {
            $primary = $show->streamers->firstWhere('pivot.is_primary',true) ?? $show->streamers->first();
            // Never attribute another team's entire show to this bank account.
            if (!$primary || !in_array((int)$primary->id,$ids,true) || $show->streamers->contains(fn($s)=>!in_array((int)$s->id,$ids,true))) {
                $problems[] = $show->title.' — mixed or unverified team ownership.';
                continue;
            }
            $pay = $lines->get($show->id,collect());
            if ($pay->contains(fn($p)=>!in_array((int)$p->streamer_id,$ids,true) || ($p->batch && (int)$p->batch->business_id !== (int)$run->business_id))) {
                $problems[] = $show->title.' — compensation attribution needs review.';
                continue;
            }
            // Only one wages/all-pay run may claim this show's transfer.
            $wageRuns = $pay->filter(fn($p)=>$p->batch && in_array($p->batch->kind,[null,'wages'],true))->pluck('weekly_payout_batch_id')->unique();
            if ($wageRuns->count() !== 1 || (int)$wageRuns->first() !== (int)$run->id) {
                $problems[] = $show->title.' — transfer run ownership is ambiguous.';
                continue;
            }
            $earnings = ProfitShareFormula::earningsForShow($show);
            $pl = $show->profitAndLoss();
            $main = $pay->where('streamer_id',$primary->id)->whereNotIn('payout_type',['show_hours'])->values();
            $expected = $show->streamers->every(fn($s)=>$pay->where('streamer_id',$s->id)->whereNotIn('payout_type',['show_hours'])->count() === 1);
            if ($earnings === null || !$pl['cogs_recorded'] || !$expected || $main->count() !== 1 || $pay->contains(fn($p)=>$p->calculated_payout === null)) {
                $problems[] = $show->title.' — missing earnings, approved costs or pay lines.';
                continue;
            }
            // Use saved payout amounts, not today's compensation rates.
            $showCost = $main->first()->product_cost ?? $pl['cogs'];
            $net += $earnings;
            $cost += (float)$showCost;
            foreach ($pay as $p) {
                $amount = (float)$p->calculated_payout + (float)$p->loan_repayment_deducted + (float)$p->ledger_charges_deducted - (float)$p->tips_included;
                if (in_array($p->payout_type,PayRunSchedules::SHARE_TYPES,true)) $share += $amount;
                elseif (in_array($p->payout_type,['show_hours','hourly','pwe_labels'],true)) $wages += $amount;
                else $other += $amount;
            }
            $included++;
        }
        $pay = round($wages+$share+$other,2);
        // Customer's stated formula: net sales less product and all show compensation.
        $revenue = round($net-$cost-$pay,2);
        return [
            'label'=>trim((string)Setting::get(self::LABEL,'Inventory repurchase')) ?: 'Inventory repurchase',
            'shows'=>$included,'expected_shows'=>$showIds->count(),'problems'=>$problems,
            'net'=>round($net,2),'product_cost'=>round($cost,2),'wages'=>round($wages,2),
            'share'=>round($share,2),'other'=>round($other,2),'pay'=>$pay,
            'business_revenue'=>$problems ? null : $revenue,
            'transfer'=>$problems ? null : round($cost+$revenue,2),
            'provisional'=>$run->status==='draft' || $lines->flatten(1)->contains(fn($p)=>!$p->batch || !in_array($p->batch->status,['finalized','submitted_to_adp','paid'],true)),
        ];
    }
}
