<?php
namespace App\Services;

use App\Models\Payout;
use App\Models\Streamer;
use App\Models\WeeklyPayoutBatch;
use Illuminate\Support\Facades\DB;

final class MarketplacePayroll
{
    public function sync(WeeklyPayoutBatch $batch, bool $existingOnly = false): array
    {
        return DB::transaction(function () use ($batch, $existingOnly) {
            $locked = WeeklyPayoutBatch::query()->lockForUpdate()->findOrFail($batch->id);
            return $this->syncLocked($locked, $existingOnly);
        });
    }

    private function syncLocked(WeeklyPayoutBatch $batch, bool $existingOnly): array
    {
        if ($batch->status !== 'draft' || !$batch->business_id || !in_array($batch->kind,[null,'wages','share','tips'],true)) return [];
        $warnings = [];
        $orders = DB::table('marketplace_orders as m')->join('streamers as s','s.id','=','m.streamer_id')
            ->whereNull('m.house_business_id')->whereNull('m.included_show_id')->where('s.business_id',$batch->business_id)->whereDate('m.ordered_at','>=',$batch->week_start->toDateString())
            ->whereDate('m.ordered_at','<=',$batch->week_end->toDateString())->orderBy('m.id')->lockForUpdate()->get(['m.*']);
        $earnings = app(MarketplaceEarnings::class)->forOrders($orders);
        $keep = [];
        foreach ($orders as $order) {
            $member = Streamer::find($order->streamer_id);
            $entry = $earnings[$order->id];
            if (!$member || $entry['net'] === null || in_array($entry['state'],MarketplaceEarnings::BLOCKED_STATES,true)) {
                $warnings[] = "Marketplace order #{$order->id}: earnings unavailable or conflicting.";
                continue;
            }
            $type = $member->compensationValue('payout_type');
            $monthlyTips = (bool) DB::table('businesses')->where('id',$batch->business_id)->value('tips_monthly');
            $tips = $member->compensationValue('include_tips',false) ? (float)$entry['tips'] : 0.0;
            $kind = \App\Support\PayRunSchedules::kindOfType($type);
            $components = [];
            $basis = null;
            $cost = null;
            $burden = null;
            if ($batch->kind === null || $batch->kind === $kind) {
                if ($type === 'sales_split') {
                    $cut = $member->compensationValue('house_cut_percentage');
                    $basis = $member->compensationValue('sales_split_basis') === 'gross' ? $order->subtotal : $entry['net'];
                    if ($cut === null || $cut < 0 || $cut > 100 || $basis === null || $basis < 0) {
                        $warnings[] = "Marketplace order #{$order->id}: invalid sales split inputs.";
                        continue;
                    }
                    $pay = round($basis*(100-$cut)/100,2);
                } elseif (in_array($type,['profit_share','hybrid'],true)) {
                    $pct = $member->compensationValue('payout_percentage');
                    $cost = $order->accounting_product_cost;
                    $burden = $order->accounting_burden ?? (\App\Support\ProfitShareFormula::ratePerShipment() === null ? 0.0 : null);
                    if ($pct === null || $pct < 0 || $pct > 100 || $cost === null || $burden === null || (int)$order->accounting_streamer_id !== (int)$member->id || (int)$order->accounting_business_id !== (int)$batch->business_id) {
                        $warnings[] = "Marketplace order #{$order->id}: confirmed product cost, burden and profit share rate required.";
                        continue;
                    }
                    $basis = \App\Support\ProfitShareFormula::netRevenue((float)$entry['net'],(float)$cost,(float)$burden);
                    if ($basis < 0) {
                        $warnings[] = "Marketplace order #{$order->id}: negative profit requires review.";
                        continue;
                    }
                    $pay = round($basis*$pct/100,2);
                } else {
                    $warnings[] = "Marketplace order #{$order->id}: {$type} compensation requires verified non-sale inputs.";
                    continue;
                }
                $pay = round($pay+($monthlyTips?0:$tips),2);
                // Marketplace has no livestream hours. Only the sale-based hybrid
                // component applies; hourly work remains on ordinary time records.
                if ($type === 'hybrid' && $member->burden_rate_type && (float)$member->burden_rate_value > 0) {
                    if ($member->burden_rate_type !== 'percentage') {
                        $warnings[] = "Marketplace order #{$order->id}: fixed hybrid burden requires review.";
                        continue;
                    }
                    $pay = round($pay + round(($pay+($monthlyTips?$tips:0))*(float)$member->burden_rate_value/100,4),2);
                }
                $feeType = $member->owner_fee_type ?: \App\Models\Setting::get('default_owner_fee_type','');
                $feeValue = $member->owner_fee_type ? (float)$member->owner_fee_value : (float)\App\Models\Setting::get('default_owner_fee_value',0);
                $deduct = $member->owner_fee_type ? $member->owner_fee_deduct_from_payout : (bool)\App\Models\Setting::get('default_owner_fee_deduct_from_payout',true);
                if ($tips < 0 || ($feeValue > 0 && $feeType !== 'percentage')) {
                    $warnings[] = "Marketplace order #{$order->id}: negative tips or fixed owner fee require review.";
                    continue;
                }
                $fee = $feeType==='percentage' && $feeValue>0 ? round($pay*$feeValue/100,2) : 0;
                $components['sale'] = ['payout_type'=>$type,'calculated_payout'=>$deduct?max(0,round($pay-$fee,2)):$pay,'tips_included'=>$monthlyTips?0:$tips,'owner_fee_deducted'=>$fee,'product_cost'=>$cost,'burden_amount'=>$burden];
            }
            if ($monthlyTips && $tips>0 && in_array($batch->kind,[null,'tips'],true)) $components['tips'] = ['payout_type'=>'show_tips','calculated_payout'=>$tips,'tips_included'=>$tips];
            foreach ($components as $component=>$values) {
                $line = Payout::where('marketplace_order_id',$order->id)->where('marketplace_component',$component)->lockForUpdate()->first();
                if ($line && ($line->status !== 'draft' || ($line->weekly_payout_batch_id !== null && (int)$line->weekly_payout_batch_id !== (int)$batch->id))) {
                    $warnings[] = "Marketplace order #{$order->id}: {$component} already belongs to another or closed payout.";
                    continue;
                }
                if ($existingOnly && (!$line || (int) $line->weekly_payout_batch_id !== (int) $batch->id)) continue;
                if ($line && ($line->isManualPayrollAmount() || ($existingOnly && !$line->isAutomaticPayrollAmount('marketplace_formula')))) {
                    $keep[] = $line->id;
                    if (round((float)$line->calculated_payout,2) !== round((float)$values['calculated_payout'],2))
                        $warnings[] = "Marketplace payout #{$line->id}: saved manual or legacy payment kept; review current earnings.";
                    continue;
                }
                $identity = "marketplace:{$order->id}:{$component}";
                if (in_array($identity, $batch->payout_exclusions ?? [], true)) continue;
                $hash = hash('sha256', json_encode([$entry, $order->subtotal, $cost, $burden], JSON_THROW_ON_ERROR));
                if ($existingOnly && !$line->automaticInputChanged('marketplace_formula', $hash)) continue;
                $line ??= new Payout;
                $line->forceFill($values+[
                    'marketplace_order_id'=>$order->id,'marketplace_component'=>$component,'weekly_payout_batch_id'=>$batch->id,
                    'streamer_id'=>$member->id,'whatnot_channel_id'=>$order->whatnot_channel_id,'show_id'=>null,
                    'gross_show_revenue'=>$component==='sale'?$entry['net']:0,'hours_worked'=>0,'net_revenue_basis'=>$component==='sale'?$basis:null,
                    'owner_fee_deducted'=>0,'loan_repayment_deducted'=>0,'ledger_charges_deducted'=>0,
                    'calculation_notes'=>"Marketplace order #{$order->id}: matched ledger earnings, {$type}; corrections already included in net.",
                    'status'=>'draft',
                ]);
                $line->saveAutomaticCalculation('marketplace_formula', $hash);
                $keep[]=$line->id;
            }
        }
        // Only refresh our own draft rows; finalized payments are immutable.
        if (!$existingOnly) {
            Payout::where('weekly_payout_batch_id',$batch->id)->whereNotNull('marketplace_order_id')->where('status','draft')->whereNotIn('id',$keep ?: [0])->get()
                ->reject(fn ($line) => $line->isManualPayrollAmount())->each->delete();
        }
        return array_values(array_unique($warnings));
    }
}
