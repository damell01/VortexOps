<?php

namespace App\Services;

use App\Models\InventoryLot;
use App\Models\InventoryStock;
use App\Models\PalletLine;
use App\Models\Product;

/**
 * Single source of truth for FIFO lot costing.
 *
 * Every place stock arrives at a known cost opens a lot here; every place
 * stock genuinely leaves (sold, given away, damaged beyond use — not just
 * moved to another location) consumes the oldest lots first. This replaces
 * three different "recompute the average" implementations that used to
 * disagree with each other (a lifetime-cumulative WAC, and two separate
 * full-recomputes from PalletLine history using different quantity bases).
 *
 * products.average_cost stays the same persisted column every existing
 * reader already knows — this only changes what feeds it: the weighted
 * average of what a product's currently on-hand stock actually cost, not
 * everything ever bought.
 */
class InventoryLotService
{
    /**
     * Open a lot for stock arriving at a known cost.
     *
     * A qty or cost of zero (or less) creates no lot — the same "skip cost
     * math on an unknown/free receipt" convention every intake path already
     * used, since a costless lot would only corrupt the average. The
     * caller's own bookkeeping (e.g. total_units_received) is untouched by
     * this call; that stays a separate, lifetime-volume concern.
     */
    public function open(Product $item, float $qty, float $unitCost, array $attributes = []): ?InventoryLot
    {
        if ($qty <= 0 || $unitCost <= 0) {
            return null;
        }

        $lot = InventoryLot::create(array_merge([
            'product_id'         => $item->id,
            'quantity'           => $qty,
            'unit_cost'          => $unitCost,
            'remaining_quantity' => $qty,
            'source'             => InventoryLot::SOURCE_RECEIVED,
            'status'             => InventoryLot::STATUS_ACTIVE,
            'received_at'        => now(),
        ], $attributes));

        $this->recompute($item);

        return $lot;
    }

    /**
     * Record a receipt after its stock has been credited in the same transaction.
     * Reconcile older lots first so the new receipt cannot absorb old shrinkage.
     */
    public function openReceipt(Product $item, float $qty, float $unitCost, array $attributes = []): ?InventoryLot
    {
        $previousOnHand = max(0, $this->onHand($item) - $qty);
        $covered = (float) $this->remainingLots($item)->sum('remaining_quantity');
        $this->consume($item, round($covered - $previousOnHand, 4));

        return $this->open($item, $qty, $unitCost, $attributes);
    }

    public function projectReceiptCost(Product $item, float $qty, float $unitCost): float
    {
        $onHand = $this->onHand($item);
        $value = $qty * $unitCost;

        // Keep the newest stock after accounting for any excess older lots.
        foreach ($this->remainingLots($item)->orderByDesc('received_at')->orderByDesc('id')->get() as $lot) {
            if ($onHand <= 0) {
                break;
            }

            $kept = min($onHand, (float) $lot->remaining_quantity);
            $onHand -= $kept;
            $qty += $kept;
            $value += $kept * (float) $lot->unit_cost;
        }

        return round($value / $qty, 4);
    }

    private function onHand(Product $item): float
    {
        return max(0, (float) InventoryStock::withoutGlobalScope('streamerLocationOverride')
            ->where('inventory_item_id', $item->id)->sum('quantity'));
    }

    private function remainingLots(Product $item): \Illuminate\Database\Eloquent\Builder
    {
        return InventoryLot::where('product_id', $item->id)
            ->where('status', InventoryLot::STATUS_ACTIVE)
            ->where('remaining_quantity', '>', 0);
    }

    /**
     * Deplete the oldest active lots first for stock that has genuinely
     * left — a sale, a giveaway, damage, a physical-count shrinkage.
     *
     * Capped at whatever the lots actually cover: a gap between
     * InventoryStock and lot coverage (stock received before this system
     * existed, or before a backfill has run) is a data-quality fact to
     * reconcile later, never a reason to block a real operation.
     */
    public function consume(Product $item, float $qty): void
    {
        if ($qty <= 0) {
            return;
        }

        $remaining = $qty;

        // Locked and re-queried here rather than through Product::activeLotsFifo()
        // so concurrent depletions (a show sale and a physical count landing at
        // the same instant) can't both read the same remaining_quantity and
        // over-consume the lot between them.
        $lots = $this->remainingLots($item)
            ->orderBy('received_at')->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($lots as $lot) {
            if ($remaining <= 0) {
                break;
            }

            $remaining -= $lot->deduct($remaining);
        }

        $this->recompute($item);
    }

    /**
     * Recompute and persist average_cost from what's currently on hand.
     *
     * Left untouched when every lot is depleted (sold out) rather than reset
     * to 0 — Product::costBasis() promises "the cost to measure a sale price
     * against," and the last real price paid is a more honest answer than
     * zero until new stock arrives and opens a fresh lot.
     */
    public function recompute(Product $item): void
    {
        $totals = $this->remainingLots($item)
            ->selectRaw('SUM(remaining_quantity * unit_cost) as val, SUM(remaining_quantity) as qty')
            ->first();

        if ($totals && (float) $totals->qty > 0) {
            $item->forceFill([
                'average_cost' => round((float) $totals->val / (float) $totals->qty, 4),
            ])->save();
        }
    }

    /**
     * Undo a receipt's contribution to cost when its pallet is archived.
     */
    public function releaseForPalletLine(PalletLine $line): void
    {
        $productIds = InventoryLot::where('pallet_line_id', $line->id)->pluck('product_id')->unique();

        InventoryLot::where('pallet_line_id', $line->id)->delete();

        foreach ($productIds as $productId) {
            $product = Product::find($productId);

            if ($product) {
                $this->recompute($product);
            }
        }
    }
}
