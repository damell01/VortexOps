<?php

namespace App\Services;

use App\Models\InventoryLot;
use App\Models\InventoryStock;
use App\Models\PalletLine;
use App\Models\Product;

/**
 * Single source of truth for on-hand weighted-average costing.
 *
 * Every place stock arrives at a known cost opens a lot here; every place
 * stock genuinely leaves (sold, given away, damaged beyond use — not just
 * moved to another location) consumes remaining lot balances proportionally. This replaces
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
        if (! is_finite($qty) || ! is_finite($unitCost) || $qty <= 0 || $unitCost < 0) {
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
        if (! is_finite($qty) || $qty <= 0 || ! is_finite($unitCost) || $unitCost < 0) {
            throw new \InvalidArgumentException('Projected receipts require positive quantity and nonnegative cost.');
        }
        $onHand = $this->onHand($item);
        $value = $qty * $unitCost;

        // Project using the same proportional depletion as the live receipt.
        $totals = $this->remainingLots($item)
            ->selectRaw('SUM(remaining_quantity * unit_cost) as val, SUM(remaining_quantity) as qty')
            ->first();
        $covered = (float) ($totals?->qty ?? 0);
        $kept = min($onHand, $covered);
        if ($covered > 0) {
            $value += $kept * (float) $totals->val / $covered;
            $qty += $kept;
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
     * Deplete active lots proportionally for stock that has genuinely
     * left — a sale, a giveaway, damage, a physical-count shrinkage.
     *
     * Capped at whatever the lots actually cover: a gap between
     * InventoryStock and lot coverage (stock received before this system
     * existed, or before a backfill has run) is a data-quality fact to
     * reconcile later, never a reason to block a real operation.
     */
    public function consume(Product $item, float $qty, ?array &$allocations = null, bool $fifo = false): ?float
    {
        if ($qty <= 0) {
            return null;
        }

        // Receipt lots retain their original prices; consume their remaining
        // balances proportionally so sales preserve the moving weighted average.
        // Allocate in hundredths (the lot quantity column's precision).
        $lots = $this->remainingLots($item)
            ->orderBy('received_at')->orderBy('id')
            ->lockForUpdate()
            ->get();
        $total = (int) round((float) $lots->sum('remaining_quantity') * 100);
        if ($total <= 0) {
            return null;
        }
        $take = min($total, (int) round($qty * 100));
        $allocations = [];
        $cumulative = 0;
        $allocated = 0;
        $value = 0.0;
        foreach ($lots as $lot) {
            $cumulative += (int) round((float) $lot->remaining_quantity * 100);
            $target = $fifo ? min($take, $cumulative) : (int) round($take * $cumulative / $total);
            $deduction = $target - $allocated;
            if ($deduction > 0) {
                $value += ($deduction / 100) * (float) $lot->unit_cost;
                $lot->deduct($deduction / 100);
                $allocations[] = ['lot_id' => $lot->id, 'quantity' => $deduction / 100, 'unit_cost' => (float) $lot->unit_cost];
            }
            $allocated = $target;
        }

        $this->recompute($item);

        // A partially covered deduction cannot establish a reliable cost for all units.
        return $take > 0 && $take === (int) round($qty * 100) ? round($value / ($take / 100), 4) : null;
    }

    /** FIFO can only be activated for verified, single-location product pools.
     * Existing purchase lots have no location identifier; never guess which
     * receipt sits on a shelf when multiple locations hold the same product.
     */
    public function assertFifoReady(Product $item, int $locationId): void
    {
        $stocks = InventoryStock::withoutGlobalScope('streamerLocationOverride')
            ->where('inventory_item_id', $item->id)->where('quantity', '>', 0)
            ->orderBy('id')->lockForUpdate()->get();
        $lots = $this->remainingLots($item)->orderBy('id')->lockForUpdate()->get();
        if ($stocks->count() !== 1 || (int) $stocks->first()->inventory_location_id !== $locationId
            || abs((float) $stocks->sum('quantity') - (float) $lots->sum('remaining_quantity')) > 0.005) {
            throw new \RuntimeException('FIFO requires reconciled purchase lots at one verified stock location. Review inventory before posting.');
        }
    }

    /** Restore an original receipt allocation, never substitute today's cost. */
    public function restoreAllocation(Product $item, array $allocation, float $qty): void
    {
        $lot = InventoryLot::where('product_id', $item->id)->whereKey($allocation['lot_id'])->lockForUpdate()->first();
        if (! $lot || $lot->status === InventoryLot::STATUS_QUARANTINED
            || abs((float) $lot->unit_cost - (float) $allocation['unit_cost']) > 0.00005
            || (float) $lot->remaining_quantity + $qty > (float) $lot->quantity + 0.005) {
            throw new \RuntimeException('Original FIFO receipt is missing, corrected or cannot accept the reversal. Reconcile before restoring stock.');
        }
        $lot->update(['remaining_quantity' => round((float) $lot->remaining_quantity + $qty, 2),
            'status' => InventoryLot::STATUS_ACTIVE]);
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
