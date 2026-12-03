<?php

namespace App\Services;

use App\Jobs\SendLowStockNotification;
use App\Models\Product;
use App\Models\InventoryLocation;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    public function __construct(private NotificationRouter $notificationRouter) {}

    private const COSTED_INTAKE = ['opening', 'breakdown'];

    /**
     * The stock row for an item at a location, held until the transaction ends.
     *
     * Every method here that reduces stock already took this lock; the two that
     * did not were the two that raise it, and one of those is the dangerous
     * one. adjustStock writes an absolute quantity rather than a delta, so a
     * receipt landing between its read and its write is not merely miscounted,
     * it is erased: 20 on hand, a scan adds 10, a count submitted as 14 reads
     * the stale 20 and stores 14 — the ten units are gone from the record with
     * nothing to show they arrived.
     *
     * addStock's own total was never at risk, since increment() is a single
     * statement, but the before/after it writes onto the movement were read
     * outside any lock and could describe a different row than the one that
     * ended up stored.
     */
    private function lockedStock(Product $item, InventoryLocation $location): InventoryStock
    {
        InventoryStock::firstOrCreate(
            ['inventory_item_id' => $item->id, 'inventory_location_id' => $location->id],
            ['quantity' => 0],
        );

        // Re-read rather than use what firstOrCreate returned: the lock is the
        // point, and that call does not take one.
        return InventoryStock::where('inventory_item_id', $item->id)
            ->where('inventory_location_id', $location->id)
            ->lockForUpdate()
            ->first();
    }

    public function addStock(
        Product $item,
        InventoryLocation $location,
        float $quantity,
        string $movementType = 'opening',
        ?string $reason = null,
        ?float $unitCost = null,
        ?\DateTimeInterface $receivedAt = null,
    ): InventoryMovement {
        if (! is_finite($quantity) || $quantity <= 0) {
            throw new \RuntimeException('Stock quantity must be greater than zero.');
        }

        if ($unitCost !== null && (! is_finite($unitCost) || $unitCost < 0)) {
            throw new \RuntimeException('Receipt cost must be a finite, nonnegative amount.');
        }

        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $location, $quantity, $movementType, $reason, $unitCost, $receivedAt) {
            $stock = $this->lockedStock($item, $location);
            if (config('inventory-costing.fifo', false)) {
                app(InventoryLotService::class)->assertFifoReady($item, $location->id);
                if (!in_array($movementType, self::COSTED_INTAKE, true) || $unitCost === null) {
                    throw new \RuntimeException('FIFO stock intake requires a verified unit cost.');
                }
            }

            // A receipt logged after the fact keeps the day it actually arrived,
            // which is what Inventory Age counts from. Never in the future.
            $receivedAt = $receivedAt && $receivedAt < now()->startOfDay()
                ? \Illuminate\Support\Carbon::instance($receivedAt)->setTimeFrom(now())
                : null;

            $before = (float) $stock->quantity;
            $stock->increment('quantity', $quantity);

            // Record every intake, including additions to already stocked products.
            {
                $previouslyReceived = (float) ($item->total_units_received ?? 0) > 0;
                DB::table('inventory_arrival_events')->insert([
                    'product_id' => $item->id,
                    'location_id' => $location->id,
                    'kind' => $before > 0 ? 'stock_added' : ($previouslyReceived ? 'restocked' : 'new'),
                    'quantity_before' => $before,
                    'quantity_after' => $before + $quantity,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $receiptCost = in_array($movementType, self::COSTED_INTAKE, true) ? $unitCost : null;
            $movement = InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'from_location_id' => null,
                'to_location_id' => $location->id,
                'quantity' => $quantity,
                'quantity_before' => $before,
                'quantity_after' => $before + $quantity,
                'unit_cost' => $receiptCost,
                'reference_unit_cost' => $receiptCost === null ? $item->fresh()?->costBasis() : null,
                'movement_type' => $movementType,
                'reason' => $reason,
                'created_by' => Auth::id(),
            ]);
            if ($receivedAt) $movement->forceFill(['created_at' => $receivedAt])->saveQuietly();

            if (in_array($movementType, self::COSTED_INTAKE, true) && $unitCost !== null && $unitCost >= 0) {
                DB::table('products')->where('id', $item->id)->increment('total_units_received', $quantity);
                app(InventoryLotService::class)->openReceipt($item, $quantity, $unitCost, array_filter(['received_at' => $receivedAt, 'location_id' => $location->id], fn ($v) => $v !== null));
            }

            $this->notifyIfLowStock($item);
            return $movement;
        }));
    }

    public function transferStock(
        Product $item,
        InventoryLocation $from,
        InventoryLocation $to,
        float $quantity,
        ?string $reason = null
    ): InventoryMovement {
        if (! is_finite($quantity) || $quantity <= 0) {
            throw new \RuntimeException('Transfer quantity must be greater than zero.');
        }
        if ($from->is($to)) {
            throw new \RuntimeException('Choose a different destination location.');
        }

        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $from, $to, $quantity, $reason) {
            $fromStock = InventoryStock::where('inventory_item_id', $item->id)
                ->where('inventory_location_id', $from->id)
                ->lockForUpdate()
                ->first();

            if (! $fromStock || $fromStock->quantity < $quantity) {
                throw new \RuntimeException("Insufficient stock at {$from->name}. Available: " . ($fromStock?->quantity ?? 0));
            }

            $allocations = null;
            if (config('inventory-costing.fifo', false)) {
                $lots = app(InventoryLotService::class);
                $lots->assertFifoReady($item, $from->id);
                $allocations = $lots->transferLocation($item, $quantity, $from->id, $to->id);
            }
            $before = (float) $fromStock->quantity;
            $fromStock->decrement('quantity', $quantity);

            InventoryStock::firstOrCreate(
                ['inventory_item_id' => $item->id, 'inventory_location_id' => $to->id],
                ['quantity' => 0]
            );
            // Re-read under lock so concurrent transfers cannot both miss the
            // same destination row between firstOrCreate and increment.
            $toStock = InventoryStock::where('inventory_item_id', $item->id)
                ->where('inventory_location_id', $to->id)
                ->lockForUpdate()
                ->first();
            $toStock->increment('quantity', $quantity);

            if ($before - $quantity <= 0) {
                DB::table('inventory_arrival_events')->insert([
                    'product_id' => $item->id, 'location_id' => $from->id,
                    'kind' => 'sold_out', 'quantity_before' => $before,
                    'quantity_after' => $before - $quantity,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            if ((float) $toStock->quantity - $quantity <= 0) {
                DB::table('inventory_arrival_events')->insert([
                    'product_id' => $item->id, 'location_id' => $to->id,
                    'kind' => 'restocked', 'quantity_before' => (float) $toStock->quantity - $quantity,
                    'quantity_after' => (float) $toStock->quantity,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $movement = InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'from_location_id' => $from->id,
                'to_location_id' => $to->id,
                'quantity' => $quantity,
                'quantity_before' => $before,
                'quantity_after' => $before - $quantity,
                ...($allocations !== null ? ['lot_allocations' => $allocations] : []),
                'movement_type' => 'transfer',
                'reason' => $reason,
                'created_by' => Auth::id(),
            ]);

            $this->notifyIfLowStock($item);
            return $movement;
        }));
    }

    public function adjustStock(
        Product $item,
        InventoryLocation $location,
        float $newQuantity,
        ?string $reason = null,
        string $movementType = 'adjustment',
        ?string $referenceType = null,
        ?int $referenceId = null,
        bool $notify = true,
    ): InventoryMovement {
        if (! is_finite($newQuantity) || $newQuantity < 0) {
            throw new \RuntimeException('Stock quantity cannot be negative.');
        }

        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $location, $newQuantity, $reason, $movementType, $referenceType, $referenceId, $notify) {
            $stock = $this->lockedStock($item, $location);

            $diff = $newQuantity - (float) $stock->quantity;

            if ($diff == 0) {
                return new InventoryMovement([
                    'inventory_item_id' => $item->id,
                    'quantity' => 0,
                    'movement_type' => $movementType,
                    'reason' => 'No change — quantity already at ' . $newQuantity,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                    'created_by' => Auth::id(),
                ]);
            }

            $fifo = config('inventory-costing.fifo', false);
            if ($fifo) {
                app(InventoryLotService::class)->assertFifoReady($item, $location->id);
                if ($diff > 0 && $movementType !== 'show_reversal') throw new \RuntimeException('Use costed stock intake for a positive FIFO correction.');
            }
            $before = (float) $stock->quantity;
            $stock->update(['quantity' => $newQuantity]);
            if ($before > 0 && $newQuantity <= 0) {
                DB::table('inventory_arrival_events')->insert([
                    'product_id' => $item->id,
                    'location_id' => $location->id,
                    'kind' => 'sold_out',
                    'quantity_before' => $before,
                    'quantity_after' => $newQuantity,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif ($before <= 0 && $newQuantity > 0) {
                DB::table('inventory_arrival_events')->insert([
                    'product_id' => $item->id,
                    'location_id' => $location->id,
                    'kind' => (float) ($item->total_units_received ?? 0) > 0 ? 'restocked' : 'new',
                    'quantity_before' => $before,
                    'quantity_after' => $newQuantity,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Snapshot the cost actually removed, not the post-sale average.
            // A reversal restores the historical cost, even after later receipts.
            $movementCost = null;
            $allocations = null;
            if ($diff < 0) {
                $movementCost = app(InventoryLotService::class)->consume($item, abs($diff), $allocations, $fifo, $location->id);
            } elseif ($movementType === 'show_reversal') {
                $movementCost = $this->restoreShowCost($item, $location, $diff, $referenceType, $referenceId, $allocations);
            }

            $movement = InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'from_location_id' => $diff < 0 ? $location->id : null,
                'to_location_id' => $diff > 0 ? $location->id : null,
                'quantity' => abs($diff),
                'quantity_before' => $before,
                'quantity_after' => $newQuantity,
                'reference_unit_cost' => $movementCost,
                ...($fifo && $allocations !== null ? ['lot_allocations' => $allocations] : []),
                'movement_type' => $movementType,
                'reason' => $reason ?? 'Manual adjustment',
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'created_by' => Auth::id(),
            ]);

            if ($notify) $this->notifyIfLowStock($item);
            return $movement;
        }));
    }

    /**
     * Match previously unreversed show deductions for this product/location/show.
     * Older deductions without a recorded cost remain explicitly uncosted;
     * never invent their price from today's average. FIFO matching here is
     * for the reversal audit trail only, not the inventory valuation method.
     */
    private function restoreShowCost(Product $item, InventoryLocation $location, float $quantity, ?string $referenceType, ?int $referenceId, ?array &$allocations = null): ?float
    {
        $allocations = [];
        $events = InventoryMovement::query()
            ->where('inventory_item_id', $item->id)
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->where(function ($q) use ($location) {
                $q->where(fn ($q) => $q->where('from_location_id', $location->id)
                    ->whereIn('movement_type', ['show_sale', 'giveaway', 'promo', 'show_other']))
                    ->orWhere(fn ($q) => $q->where('to_location_id', $location->id)
                        ->where('movement_type', 'show_reversal'));
            })
            ->orderBy('id')->lockForUpdate()->get();

        $pending = [];
        foreach ($events as $event) {
            if ($event->movement_type !== 'show_reversal') {
                if (! empty($event->lot_allocations)) {
                    foreach ($event->lot_allocations as $allocation) {
                        $pending[] = ['qty' => (int) round($allocation['quantity'] * 100),
                            'cost' => $allocation['unit_cost'], 'allocation' => $allocation];
                    }
                } else {
                    $pending[] = ['qty' => (int) round(abs($event->signedChange()) * 100),
                        'cost' => $event->reference_unit_cost];
                }
                continue;
            }
            $used = (int) round(abs($event->signedChange()) * 100);
            foreach ($pending as &$entry) {
                $take = min($entry['qty'], $used);
                $entry['qty'] -= $take;
                $used -= $take;
                if ($used <= 0) break;
            }
            unset($entry);
        }

        $needed = (int) round($quantity * 100);
        $left = $needed;
        $known = 0;
        $value = 0.0;
        $lots = app(InventoryLotService::class);
        foreach ($pending as $entry) {
            if ($left <= 0) break;
            $take = min($entry['qty'], $left);
            $left -= $take;
            if ($take <= 0) continue;
            if (config('inventory-costing.fifo', false) && !isset($entry['allocation']['location_id'])) {
                throw new \RuntimeException('Legacy deduction has no verified FIFO allocation; reconcile before reversal.');
            }
            if ($entry['cost'] === null) continue;
            $cost = (float) $entry['cost'];
            if ($cost < 0) continue;
            if (isset($entry['allocation'])) {
                $lots->restoreAllocation($item, $entry['allocation'], $take / 100);
                $allocations[] = array_merge($entry['allocation'], ['quantity' => $take / 100]);
            } else {
                $lots->open($item, $take / 100, $cost, [
                    'source' => \App\Models\InventoryLot::SOURCE_ADJUSTMENT,
                ]);
            }
            $known += $take;
            $value += ($take / 100) * $cost;
        }

        if (config('inventory-costing.fifo', false) && $known !== $needed) throw new \RuntimeException('FIFO reversal is not fully covered by historical allocations.');
        return $needed > 0 && $known === $needed ? round($value / ($known / 100), 4) : null;
    }

    /** Apply a scanner's relative correction under the same lock as its write. */
    public function adjustStockBy(Product $item, InventoryLocation $location, float $delta, ?string $reason = null): InventoryMovement
    {
        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $location, $delta, $reason) {
            $stock = $this->lockedStock($item, $location);

            return $this->adjustStock($item, $location, (float) $stock->quantity + $delta, $reason);
        }));
    }

    public function markDamaged(
        Product $item,
        InventoryLocation $from,
        InventoryLocation $damagedLocation,
        float $quantity,
        ?string $reason = null
    ): InventoryMovement {
        if (! is_finite($quantity) || $quantity <= 0) {
            throw new \RuntimeException('Transfer quantity must be greater than zero.');
        }
        if ($from->is($damagedLocation)) {
            throw new \RuntimeException('Choose a different destination location.');
        }

        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $from, $damagedLocation, $quantity, $reason) {
            $fromStock = InventoryStock::where('inventory_item_id', $item->id)
                ->where('inventory_location_id', $from->id)
                ->lockForUpdate()
                ->first();

            if (! $fromStock || $fromStock->quantity < $quantity) {
                throw new \RuntimeException("Insufficient stock at {$from->name}.");
            }

            $allocations = null;
            if (config('inventory-costing.fifo', false)) {
                $lots = app(InventoryLotService::class);
                $lots->assertFifoReady($item, $from->id);
                $allocations = $lots->transferLocation($item, $quantity, $from->id, $damagedLocation->id);
            }
            $before = (float) $fromStock->quantity;
            $fromStock->decrement('quantity', $quantity);

            $damagedStock = InventoryStock::firstOrCreate(
                ['inventory_item_id' => $item->id, 'inventory_location_id' => $damagedLocation->id],
                ['quantity' => 0]
            );
            $damagedStock->increment('quantity', $quantity);

            $movement = InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'from_location_id' => $from->id,
                'to_location_id' => $damagedLocation->id,
                'quantity' => $quantity,
                'quantity_before' => $before,
                'quantity_after' => $before - $quantity,
                ...($allocations !== null ? ['lot_allocations' => $allocations] : []),
                'movement_type' => 'damaged',
                'reason' => $reason,
                'created_by' => Auth::id(),
            ]);

            \App\Services\Notifier::send('damaged', new \App\Notifications\VortexAlert(
                event: 'damaged',
                title: 'Items Marked Damaged',
                body: number_format($quantity) . 'x ' . $item->name . ' moved to damaged from ' . $from->name,
                tone: 'danger',
                icon: 'heroicon-o-fire',
            ));

            $this->notifyIfLowStock($item);
            return $movement;
        }));
    }

    public function moveToReturns(
        Product $item,
        InventoryLocation $from,
        InventoryLocation $returnsLocation,
        float $quantity,
        ?string $reason = null
    ): InventoryMovement {
        if (! is_finite($quantity) || $quantity <= 0) {
            throw new \RuntimeException('Transfer quantity must be greater than zero.');
        }
        if ($from->is($returnsLocation)) {
            throw new \RuntimeException('Choose a different destination location.');
        }

        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $from, $returnsLocation, $quantity, $reason) {
            $fromStock = InventoryStock::where('inventory_item_id', $item->id)
                ->where('inventory_location_id', $from->id)
                ->lockForUpdate()
                ->first();

            if (! $fromStock || $fromStock->quantity < $quantity) {
                throw new \RuntimeException("Insufficient stock at {$from->name}.");
            }

            $allocations = null;
            if (config('inventory-costing.fifo', false)) {
                $lots = app(InventoryLotService::class);
                $lots->assertFifoReady($item, $from->id);
                $allocations = $lots->transferLocation($item, $quantity, $from->id, $returnsLocation->id);
            }
            $before = (float) $fromStock->quantity;
            $fromStock->decrement('quantity', $quantity);

            $returnStock = InventoryStock::firstOrCreate(
                ['inventory_item_id' => $item->id, 'inventory_location_id' => $returnsLocation->id],
                ['quantity' => 0]
            );
            $returnStock->increment('quantity', $quantity);

            $movement = InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'from_location_id' => $from->id,
                'to_location_id' => $returnsLocation->id,
                'quantity' => $quantity,
                'quantity_before' => $before,
                'quantity_after' => $before - $quantity,
                ...($allocations !== null ? ['lot_allocations' => $allocations] : []),
                'movement_type' => 'return',
                'reason' => $reason,
                'created_by' => Auth::id(),
            ]);

            $this->notifyIfLowStock($item);
            return $movement;
        }));
    }

    public function deductStock(
        Product $item,
        InventoryLocation $location,
        float $quantity,
        ?string $reason = null,
        ?int $referenceId = null
    ): InventoryMovement {
        if (! is_finite($quantity) || $quantity <= 0) {
            throw new \RuntimeException('Deduction quantity must be greater than zero.');
        }

        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $location, $quantity, $reason, $referenceId) {
            $stock = InventoryStock::where('inventory_item_id', $item->id)
                ->where('inventory_location_id', $location->id)
                ->lockForUpdate()
                ->first();

            if (! $stock || $stock->quantity < $quantity) {
                throw new \RuntimeException("Insufficient stock at {$location->name}. Available: " . ($stock?->quantity ?? 0));
            }

            $before = (float) $stock->quantity;
            $fifo = config('inventory-costing.fifo', false);
            if ($fifo) app(InventoryLotService::class)->assertFifoReady($item, $location->id);
            $stock->decrement('quantity', $quantity);
            $allocations = null;
            $cost = app(InventoryLotService::class)->consume($item, $quantity, $allocations, $fifo, $location->id);

            $movement = InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'from_location_id' => $location->id,
                'to_location_id' => null,
                'quantity' => $quantity,
                'quantity_before' => $before,
                'quantity_after' => $before - $quantity,
                'reference_unit_cost' => $cost,
                ...($fifo ? ['lot_allocations' => $allocations] : []),
                'movement_type' => 'sale_deduction',
                'reason' => $reason ?? 'Show sale deduction',
                'reference_type' => $referenceId ? 'deduction_request' : null,
                'reference_id' => $referenceId,
                'created_by' => Auth::id(),
            ]);

            $this->notifyIfLowStock($item);
            return $movement;
        }));
    }

    private function notifyIfLowStock(Product $item): void
    {
        SendLowStockNotification::dispatch($item->id)->afterCommit();
    }
}
