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

        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $location, $quantity, $movementType, $reason, $unitCost, $receivedAt) {
            $stock = $this->lockedStock($item, $location);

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

            if (in_array($movementType, self::COSTED_INTAKE, true) && $unitCost !== null && $unitCost > 0) {
                DB::table('products')->where('id', $item->id)->increment('total_units_received', $quantity);
                app(InventoryLotService::class)->openReceipt($item, $quantity, $unitCost, $receivedAt ? ['received_at' => $receivedAt] : []);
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

            // A drop is a real depletion (a show sale, a giveaway, shrinkage
            // found on a count) and consumes lots FIFO; an increase has no
            // known cost behind it, so it never did and still doesn't touch
            // average_cost.
            if ($diff < 0) {
                app(InventoryLotService::class)->consume($item, abs($diff));
            }

            $movement = InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'from_location_id' => $diff < 0 ? $location->id : null,
                'to_location_id' => $diff > 0 ? $location->id : null,
                'quantity' => abs($diff),
                'quantity_before' => $before,
                'quantity_after' => $newQuantity,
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
        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $from, $damagedLocation, $quantity, $reason) {
            $fromStock = InventoryStock::where('inventory_item_id', $item->id)
                ->where('inventory_location_id', $from->id)
                ->lockForUpdate()
                ->first();

            if (! $fromStock || $fromStock->quantity < $quantity) {
                throw new \RuntimeException("Insufficient stock at {$from->name}.");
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
        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $from, $returnsLocation, $quantity, $reason) {
            $fromStock = InventoryStock::where('inventory_item_id', $item->id)
                ->where('inventory_location_id', $from->id)
                ->lockForUpdate()
                ->first();

            if (! $fromStock || $fromStock->quantity < $quantity) {
                throw new \RuntimeException("Insufficient stock at {$from->name}.");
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
        return \App\Support\InventoryVisibility::withoutLocationRestrictions(fn () => DB::transaction(function () use ($item, $location, $quantity, $reason, $referenceId) {
            $stock = InventoryStock::where('inventory_item_id', $item->id)
                ->where('inventory_location_id', $location->id)
                ->lockForUpdate()
                ->first();

            if (! $stock || $stock->quantity < $quantity) {
                throw new \RuntimeException("Insufficient stock at {$location->name}. Available: " . ($stock?->quantity ?? 0));
            }

            $before = (float) $stock->quantity;
            $stock->decrement('quantity', $quantity);
            app(InventoryLotService::class)->consume($item, $quantity);

            $movement = InventoryMovement::create([
                'inventory_item_id' => $item->id,
                'from_location_id' => $location->id,
                'to_location_id' => null,
                'quantity' => $quantity,
                'quantity_before' => $before,
                'quantity_after' => $before - $quantity,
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
