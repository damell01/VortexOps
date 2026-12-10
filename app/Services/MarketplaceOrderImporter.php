<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Carbon;

final class MarketplaceOrderImporter
{
    public function import(int $channelId, int $snapshotId, bool $dryRun = true, bool $collectItemIds = false): array
    {
        if (! $dryRun && ! WhatnotApiOrderApplier::writesAllowed()) {
            throw new \RuntimeException('Verified seller API writes must be enabled.');
        }
        $snapshot = DB::table('whatnot_api_snapshots')->where('id',$snapshotId)->where('whatnot_channel_id',$channelId)->where('resource','orders')->first();
        if (! $snapshot) throw new \RuntimeException('Order snapshot not found.');
        $json = Crypt::decryptString($snapshot->payload);
        if (! hash_equals($snapshot->payload_sha256,hash('sha256',$json))) throw new \RuntimeException('Snapshot integrity check failed.');
        $items = json_decode($json,true,512,JSON_THROW_ON_ERROR)['data'] ?? null;
        if (! is_array($items) || ! array_is_list($items)) throw new \RuntimeException('Invalid order list.');
        $counts = ['marketplace'=>0,'invalid'=>0,'show_conflict'=>0,'eligible'=>0];
        $seen = [];
        $eligibleItemIds = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! array_key_exists('show_id',$item) || $item['show_id'] !== null) continue;
            $counts['marketplace']++;
            $id = $item['id'] ?? null;
            $amount = $item['amounts']['subtotal'] ?? null;
            if ((!is_string($id) && !is_int($id)) || trim((string)$id)==='' || strlen((string)$id)>191 || !is_array($amount) || ($amount['currency']??null)!=='USD' || !is_string($amount['amount']??null) || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/',$amount['amount'])) { $counts['invalid']++; continue; }
            $id = trim((string)$id);
            if (isset($seen[$id])) continue;
            $seen[$id] = true;
            if (DB::table('whatnot_show_orders')->where('whatnot_order_id',$id)->exists()) { $counts['show_conflict']++; continue; }
            try { $date = isset($item['created_at']) ? Carbon::parse($item['created_at'])->utc()->toDateTimeString() : null; } catch (\Throwable) { $counts['invalid']++; continue; }
            $counts['eligible']++;
            $status = $item['status'] ?? null;
            if ($collectItemIds && ! $dryRun && is_string($status)
                && ! in_array(strtolower($status), WhatnotApiOrderApplier::NOT_A_SALE, true)
                && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $id)) {
                $eligibleItemIds[] = $id;
            }
            if (! $dryRun) {
                DB::transaction(function () use ($channelId,$snapshotId,$id,$item,$amount,$date) {
                    $key = ['whatnot_channel_id'=>$channelId,'whatnot_order_id'=>$id];
                    DB::table('marketplace_orders')->insertOrIgnore($key+['snapshot_id'=>$snapshotId,'created_at'=>now(),'updated_at'=>now()]);
                    DB::table('marketplace_orders')->where($key)->where('snapshot_id','<=',$snapshotId)->update(['snapshot_id'=>$snapshotId,'status'=>is_string($item['status']??null)?$item['status']:null,'subtotal'=>$amount['amount'],'ordered_at'=>$date,'updated_at'=>now()]);
                });
            }
        }
        if ($collectItemIds) {
            $counts['needs_items'] = [];
            foreach (array_chunk($eligibleItemIds, 250) as $batch) {
                $savedItems = DB::table('marketplace_orders')->where('whatnot_channel_id', $channelId)
                    ->whereIn('whatnot_order_id', $batch)->pluck('item_name', 'whatnot_order_id');
                foreach ($batch as $id) {
                    if ($savedItems->has($id) && blank($savedItems->get($id))) {
                        $counts['needs_items'][] = $id;
                    }
                }
            }
        }
        return $counts;
    }
}
