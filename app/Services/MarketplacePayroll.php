<?php
namespace App\Services;

use App\Models\Payout;
use App\Models\Streamer;
use App\Models\WeeklyPayoutBatch;
use Illuminate\Support\Facades\DB;

final class MarketplacePayroll
{
    public function sync(WeeklyPayoutBatch $batch): array
    {
        if ($batch->status !== 'draft' || !$batch->business_id || !in_array($batch->kind,[null,'wages','tips'],true)) return [];
        $warnings = [];
        $orders = DB::table('marketplace_orders as m')->join('streamers as s','s.id','=','m.streamer_id')
            ->where('s.business_id',$batch->business_id)->whereDate('m.ordered_at','>=',$batch->week_start->toDateString())
            ->whereDate('m.ordered_at','<=',$batch->week_end->toDateString())->get(['m.*']);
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
            if ($type !== 'sales_split') {
                $warnings[] = "Marketplace order #{$order->id}: {$type} compensation requires review; no automatic payout created.";
                continue;
            }
            $cut = $member->compensationValue('house_cut_percentage');
            $basis = $member->compensationValue('sales_split_basis') === 'gross' ? $order->subtotal : $entry['net'];
            // Owner fees need an explicit marketplace policy; do not silently omit them.
            $fee = $member->owner_fee_type ? (float)$member->owner_fee_value : (float)\App\Models\Setting::get('default_owner_fee_value',0);
            if ($cut === null || $cut < 0 || $cut > 100 || $basis === null || $basis < 0 || $tips < 0 || $fee > 0) {
                $warnings[] = "Marketplace order #{$order->id}: compensation inputs or owner fee require review.";
                continue;
            }
            $components = [];
            if ($batch->kind !== 'tips') $components['sale'] = ['payout_type'=>'sales_split','calculated_payout'=>round($basis*(100-$cut)/100+($monthlyTips?0:$tips),2),'tips_included'=>$monthlyTips?0:$tips];
            if ($monthlyTips && $tips>0 && $batch->kind !== 'wages') $components['tips'] = ['payout_type'=>'show_tips','calculated_payout'=>$tips,'tips_included'=>$tips];
            foreach ($components as $component=>$values) {
                $line = Payout::where('marketplace_order_id',$order->id)->where('marketplace_component',$component)->lockForUpdate()->first();
                if ($line && ($line->status !== 'draft' || ($line->weekly_payout_batch_id !== null && (int)$line->weekly_payout_batch_id !== (int)$batch->id))) {
                    $warnings[] = "Marketplace order #{$order->id}: {$component} already belongs to another or closed payout.";
                    continue;
                }
                $line ??= new Payout;
                $line->forceFill($values+[
                    'marketplace_order_id'=>$order->id,'marketplace_component'=>$component,'weekly_payout_batch_id'=>$batch->id,
                    'streamer_id'=>$member->id,'whatnot_channel_id'=>$order->whatnot_channel_id,'show_id'=>null,
                    'gross_show_revenue'=>$component==='sale'?$entry['net']:0,'net_revenue_basis'=>$component==='sale'?$basis:null,
                    'owner_fee_deducted'=>0,'loan_repayment_deducted'=>0,'ledger_charges_deducted'=>0,
                    'calculation_notes'=>"Marketplace order #{$order->id}: verified ledger earnings, sales split; corrections already included in net.",
                    'status'=>'draft',
                ])->save();
                $keep[]=$line->id;
            }
        }
        // Only refresh our own draft rows; finalized payments are immutable.
        Payout::where('weekly_payout_batch_id',$batch->id)->whereNotNull('marketplace_order_id')->where('status','draft')->whereNotIn('id',$keep ?: [0])->delete();
        return array_values(array_unique($warnings));
    }
}
