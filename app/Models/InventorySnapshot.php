<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventorySnapshot extends Model
{
    protected $fillable = [
        'snapshot_date',
        'total_value',
        'total_items',
        'total_quantity',
        'average_margin',
        'location_breakdown',
        'item_type_breakdown',
        'streamer_breakdown',
        'slow_moving_items',
        'stock_outs',
    ];

    protected $casts = [
        'snapshot_date' => 'datetime',
        'total_value' => 'decimal:2',
        'average_margin' => 'decimal:2',
        'location_breakdown' => 'json',
        'item_type_breakdown' => 'json',
        'streamer_breakdown' => 'json',
        'slow_moving_items' => 'json',
        'stock_outs' => 'json',
    ];

    /**
     * Generate a new inventory snapshot with all current metrics.
     */
    public static function generateCurrent(): self
    {
        $stocks = InventoryStock::with(['item' => fn ($q) => $q->withSum('stock as snapshot_quantity', 'quantity')->withExists(['lots as snapshot_has_costed_lots' => fn ($lots) => $lots->where('status', InventoryLot::STATUS_ACTIVE)->where('remaining_quantity','>',0)]), 'location.streamer'])->where('quantity', '>=', 0)->get();

        // Which items have moved recently, in one grouped query.
        //
        // The loop below asked this per stock row — a count(*) over
        // inventory_movements for every row on the shelf — so the inventory
        // report ran 57 queries over 40 products and 97 over 80, growing one
        // for one with the catalogue. A warehouse of five thousand meant five
        // thousand round trips to draw a page.
        $movedRecently = InventoryMovement::query()
            ->whereIn('inventory_item_id', $stocks->pluck('inventory_item_id')->filter()->unique())
            ->where('created_at', '>=', now()->subDays(30))
            ->distinct()
            ->pluck('inventory_item_id')
            ->flip();

        $totalValue = 0;
        $totalItems = 0;
        $seenItems = [];
        $totalQuantity = 0;
        $locationBreakdown = [];
        $itemTypeBreakdown = [];
        $streamerBreakdown = [];
        $slowMovingItems = [];
        $stockOuts = [];

        foreach ($stocks as $stock) {
            // Before anything is received there is no weighted average, and
            // valuing that stock at zero understates the snapshot by whatever
            // the list cost says it is worth.
            $item = $stock->item;
            $cost = 0.0;
            if ($item) {
                $average = (float) $item->average_cost;
                $unit = (float) $item->unit_cost;
                $hasLots = (bool) $item->snapshot_has_costed_lots;
                // Mirror Product::costBasis without per-product queries.
                $cost = (float)$item->snapshot_quantity <= 0 && !$hasLots
                    ? ($average > 0 ? $average : max(0,$unit))
                    : ($average > 0 ? $average : ($item->average_cost !== null && $average === 0.0 && $hasLots ? 0.0 : max(0,$unit)));
            }
            $itemValue = $stock->quantity * $cost;
            $totalValue += $itemValue;
            if ((float) $stock->quantity > 0) $seenItems[$stock->inventory_item_id] = true;
            $totalQuantity += (float) $stock->quantity;

            // Location breakdown
            $locId = $stock->inventory_location_id;
            if (! isset($locationBreakdown[$locId])) {
                $locationBreakdown[$locId] = [
                    'name' => $stock->location->name,
                    'value' => 0,
                    'quantity' => 0,
                ];
            }
            $locationBreakdown[$locId]['value'] += $itemValue;
            $locationBreakdown[$locId]['quantity'] += (int) $stock->quantity;

            // Item type breakdown
            $type = $stock->item->type ?? 'Unknown';
            if (! isset($itemTypeBreakdown[$type])) {
                $itemTypeBreakdown[$type] = [
                    'value' => 0,
                    'quantity' => 0,
                ];
            }
            $itemTypeBreakdown[$type]['value'] += $itemValue;
            $itemTypeBreakdown[$type]['quantity'] += (int) $stock->quantity;

            // Streamer breakdown
            if ($stock->location->streamer_id) {
                $stId = $stock->location->streamer_id;
                if (! isset($streamerBreakdown[$stId])) {
                    $streamerBreakdown[$stId] = [
                        'name' => $stock->location->streamer?->name ?? 'Unknown',
                        'value' => 0,
                        'quantity' => 0,
                    ];
                }
                $streamerBreakdown[$stId]['value'] += $itemValue;
                $streamerBreakdown[$stId]['quantity'] += (int) $stock->quantity;
            }

            // Slow-moving items (no movement in last 30 days)
            $hasMoved = isset($movedRecently[$stock->inventory_item_id]);

            if (! $hasMoved && $stock->quantity > 0) {
                $slowMovingItems[] = [
                    'item_id' => $stock->inventory_item_id,
                    'name' => $stock->item->name,
                    'quantity' => (int) $stock->quantity,
                    'value' => $itemValue,
                ];
            }

            // Stock outs
            if ($stock->quantity == 0) {
                $stockOuts[] = [
                    'item_id' => $stock->inventory_item_id,
                    'name' => $stock->item->name,
                    'sku' => $stock->item->sku,
                ];
            }
        }

        $attributes = [
            'snapshot_date' => now(),
            'total_value' => $totalValue,
            'total_items' => count($seenItems),
            'total_quantity' => $totalQuantity,
            'average_margin' => self::calculateAverageMargin(),
            'location_breakdown' => $locationBreakdown,
            'item_type_breakdown' => $itemTypeBreakdown,
            'streamer_breakdown' => $streamerBreakdown,
            'slow_moving_items' => array_slice($slowMovingItems, 0, 10),
            'stock_outs' => array_slice($stockOuts, 0, 10),
        ];

        // An interactive restricted view must not overwrite the business snapshot.
        return auth()->check() && \App\Support\InventoryVisibility::isLimited(auth()->user())
            ? new self($attributes) : self::create($attributes);
    }

    /** Null means this old snapshot lacks a reliable per-location breakdown. */
    public function visibleValueFor(?User $user): ?float
    {
        $ids = \App\Support\InventoryVisibility::locationIdsFor($user);
        if ($ids === null) return (float) $this->total_value;
        $breakdown = $this->location_breakdown ?? [];
        if ($breakdown === [] && (float) $this->total_value !== 0.0) return null;
        foreach (array_keys($breakdown) as $id) {
            if (! ctype_digit((string) $id)) return null;
        }
        return (float) collect($breakdown)->only($ids)->sum('value');
    }

    private static function calculateAverageMargin(): ?float
    {
        return null;
    }
}
