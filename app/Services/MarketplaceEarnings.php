<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use App\Models\WhatnotLedgerEntry;

final class MarketplaceEarnings
{
    public function forOrders(iterable $orders): array
    {
        $result = [];
        foreach ($orders as $order) {
            $result[$order->id] = ['net'=>null,'tips'=>null,'corrections'=>null,'state'=>'Waiting for ledger'];
            if (DB::table('whatnot_show_orders')->where('whatnot_order_id',$order->whatnot_order_id)->exists()) {
                $result[$order->id]['state'] = 'Show conflict';
                continue;
            }
            $entries = WhatnotLedgerEntry::query()->where('whatnot_channel_id',$order->whatnot_channel_id)
                ->where('whatnot_order_id',$order->whatnot_order_id)->whereNotNull('completed_date')->get();
            if ($entries->isEmpty()) continue;
            if (DB::table('ledger_attributions')->whereIn('whatnot_ledger_entry_id',$entries->modelKeys())->whereNotNull('show_id')->whereIn('status',['approved','pending'])->exists()) {
                $result[$order->id]['state'] = 'Show ledger conflict';
                continue;
            }
            $categories = app(LedgerAttributionService::class);
            $tips = 0; $net = 0; $corrections = 0;
            foreach ($entries as $entry) {
                $category = $categories->suggestedCategory($entry);
                $cents = (int) round((float)$entry->amount * 100);
                if ($category === 'tips') { $tips += $cents; continue; }
                $net += $cents;
                if (in_array($category,['shipping','refunds','correction'],true)) $corrections += $cents;
            }
            $result[$order->id] = ['net'=>$net/100,'tips'=>$tips/100,'corrections'=>$corrections/100,'state'=>'Ledger matched — provisional'];
        }
        return $result;
    }
}
