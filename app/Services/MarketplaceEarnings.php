<?php

namespace App\Services;

use App\Models\WhatnotLedgerEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

final class MarketplaceEarnings
{
    public const BLOCKED_STATES = ['Show conflict', 'Ledger attribution conflict', 'Not a sale'];

    public function forOrders(iterable $orders): array
    {
        $result = [];
        foreach (LazyCollection::make(fn () => yield from $orders)->chunk(100) as $batch) {
            // Keep the same conservative cross-channel show-order exclusion as snapshot replay.
            $showConflicts = DB::table('whatnot_show_orders')
                ->whereIn('whatnot_order_id', $batch->pluck('whatnot_order_id')->all())
                ->distinct()->pluck('whatnot_order_id')->map(fn ($id) => strtolower($id))->flip();

            foreach ($batch->collect()->groupBy('whatnot_channel_id') as $channelId => $channelOrders) {
                $entries = WhatnotLedgerEntry::query()
                    ->leftJoin('ledger_attributions as attribution', function ($join) {
                        $join->on('attribution.whatnot_ledger_entry_id', '=', 'whatnot_ledger_entries.id')
                            ->whereIn('attribution.status', ['approved', 'pending'])
                            ->whereIn('attribution.target', ['show', 'streamer', 'house']);
                    })
                    ->where('whatnot_channel_id', $channelId)
                    ->whereIn('whatnot_order_id', $channelOrders->pluck('whatnot_order_id'))
                    ->whereNotNull('completed_date')
                    ->get(['whatnot_ledger_entries.*', 'attribution.id as existing_attribution_id'])
                    ->groupBy('whatnot_order_id');

                foreach ($channelOrders as $order) {
                    $result[$order->id] = $this->summarize(
                        $order,
                        $showConflicts->has(strtolower($order->whatnot_order_id)),
                        $entries->get($order->whatnot_order_id, collect()),
                    );
                }
            }
        }

        return $result;
    }

    private function summarize(object $order, bool $showConflict, iterable $entries): array
    {
        $empty = ['net' => null, 'tips' => null, 'corrections' => null, 'refunds' => null, 'state' => 'Waiting for ledger', 'ownership_evidence' => null, 'ownership_listing_id' => null];
        if ($showConflict) {
            return array_replace($empty, ['state' => 'Show conflict']);
        }
        if (in_array(strtolower(trim($order->status ?? '')), ['cancelled', 'canceled', 'failed'], true)) {
            return array_replace($empty, ['state' => 'Not a sale']);
        }

        $categories = app(LedgerAttributionService::class);
        $matched = false;
        $listingIds = [];
        $saleListingIds = [];
        $missingSaleListing = false;
        $net = $tips = $corrections = $refunds = 0;
        foreach ($entries as $entry) {
            if ($entry->existing_attribution_id !== null) {
                return array_replace($empty, ['state' => 'Ledger attribution conflict']);
            }
            $category = $categories->suggestedCategory($entry);
            if (! in_array($category, ['sales', 'fees', 'tips', 'shipping', 'refunds', 'correction'], true)) {
                continue;
            }

            $matched = true;
            $listingId = trim((string) $entry->listing_id);
            if ($listingId !== '') {
                $listingIds[$listingId] = true;
            }
            if ($category === 'sales' && (float) $entry->amount > 0) {
                if ($listingId === '') $missingSaleListing = true;
                else $saleListingIds[$listingId] = true;
            }
            $cents = (int) round((float) $entry->amount * 100);
            if ($category === 'tips') {
                $tips += $cents;

                continue;
            }
            $net += $cents;
            if ($category === 'refunds') { $refunds += $cents; }
            if (in_array($category, ['shipping', 'refunds', 'correction'], true)) {
                $corrections += $cents;
            }
        }

        if (! $matched) {
            return $empty;
        }

        return [
            'net' => $net / 100,
            'tips' => $tips / 100,
            'corrections' => $corrections / 100,
            'refunds' => $refunds / 100,
            'state' => 'Ledger matched — provisional',
            'ownership_listing_id' => ! $missingSaleListing && count($listingIds) === 1 && count($saleListingIds) === 1
                ? (string) array_key_first($saleListingIds) : null,
            'ownership_evidence' => match (count($listingIds)) {
                0 => 'No listing ID on matched ledger activity',
                1 => 'Listing ID '.array_key_first($listingIds),
                default => 'Multiple listing IDs on matched ledger activity',
            },
        ];
    }
}
