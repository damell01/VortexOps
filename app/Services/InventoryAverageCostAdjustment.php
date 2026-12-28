<?php

namespace App\Services;

use App\Models\InventoryLot;
use App\Models\InventoryStock;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

class InventoryAverageCostAdjustment
{
    public static function canAdjust(Product $item): bool
    {
        $user = auth()->user();
        if (! $user || ! \App\Filament\Resources\InventoryItemResource::canEdit($item)) return false;
        if ($user->isOwner() || $user->isShowSupervisor()) return true;
        return $user->hasAnyRole(['admin', 'super_admin']);
    }

    /** UI eligibility includes the same stock visibility restriction as preview and adjustment. */
    public static function canAdjustVisibleStock(Product $item): bool
    {
        return self::canAdjust($item) && ! self::hasRestrictedStock($item);
    }

    /** Real admins may correct the SKU-wide current average without seeing individual restricted locations. */
    public static function canAdjustRestrictedStock(Product $item): bool
    {
        $user = auth()->user();
        return $user && $user->hasAnyRole(['admin', 'super_admin'])
            && \App\Filament\Resources\InventoryItemResource::canAccess()
            && ! \App\Support\NavVisibility::isReadOnlyForUser(\App\Filament\Resources\InventoryItemResource::class, $user)
            && self::canAdjust($item)
            && \App\Filament\Resources\InventoryItemResource::getEloquentQuery()->whereKey($item->getKey())->exists()
            && self::hasRestrictedStock($item);
    }

    private static function hasRestrictedStock(Product $item): bool
    {
        $visible = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());
        if ($visible === null) return false;

        return InventoryStock::withoutGlobalScope('streamerLocationOverride')
            ->where('inventory_item_id', $item->id)->where('quantity', '!=', 0)
            ->whereNotIn('inventory_location_id', $visible)->exists();
    }

    private static function assertVisibleStock(Product $item): void
    {
        abort_if(self::hasRestrictedStock($item), 403,
            'This item has stock in a restricted location. Ask the owner to adjust its average cost.');
    }

    public function preview(Product $item): array
    {
        abort_unless(self::canAdjust($item), 403);
        self::assertVisibleStock($item);
        $item->refresh();
        return ['cost' => $item->costBasis(), 'quantity' => (float) $item->stock()->sum('quantity')];
    }

    /**
     * A protected correction receives only an opaque, expiring snapshot token.
     * Never put hidden quantities, locations, lot IDs or receipt costs into the form.
     */
    public function restrictedPreviewToken(Product $item): string
    {
        abort_unless(self::canAdjustRestrictedStock($item), 403);
        return DB::transaction(function () use ($item) {
            [$stocks, $lots, $locked] = $this->lockedSnapshot($item);
            return Crypt::encryptString(json_encode([
                'actor' => auth()->id(), 'item' => $locked->id,
                'expires' => now()->addMinutes(10)->timestamp,
                'snapshot' => $this->snapshotFingerprint($stocks, $lots, $locked),
            ], JSON_THROW_ON_ERROR));
        }, 3);
    }

    public function adjustRestricted(Product $item, float $cost, string $reason, string $token): void
    {
        abort_unless(self::canAdjustRestrictedStock($item), 403);
        try {
            $preview = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new RuntimeException('This correction preview is invalid or expired. Reopen it and try again.');
        }
        if (! is_array($preview) || ($preview['actor'] ?? null) !== auth()->id()
            || ($preview['item'] ?? null) !== $item->id || ($preview['expires'] ?? 0) < now()->timestamp
            || ! is_string($preview['snapshot'] ?? null)) {
            throw new RuntimeException('This correction preview is invalid or expired. Reopen it and try again.');
        }

        // No result summary (especially hidden quantities/values) is returned.
        $this->adjustInternal($item, $cost, $reason, null, 0, $preview['snapshot']);
    }

    private function lockedSnapshot(Product $item): array
    {
        $stocks = InventoryStock::withoutGlobalScope('streamerLocationOverride')->where('inventory_item_id', $item->id)->orderBy('id')->lockForUpdate()->get();
        $lots = InventoryLot::where('product_id', $item->id)->where('status', InventoryLot::STATUS_ACTIVE)
            ->where('remaining_quantity', '>', 0)->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();
        $item = Product::query()->lockForUpdate()->findOrFail($item->id);
        return [$stocks, $lots, $item];
    }

    private function snapshotFingerprint($stocks, $lots, Product $item): string
    {
        return hash('sha256', json_encode([
            $item->average_cost, $item->unit_cost,
            $stocks->map(fn ($stock) => [$stock->id, $stock->inventory_location_id, $stock->quantity])->all(),
            $lots->map(fn ($lot) => [$lot->id, $lot->remaining_quantity, $lot->unit_cost])->all(),
        ], JSON_THROW_ON_ERROR));
    }

    public function adjust(Product $item, float $cost, string $reason, ?float $expectedCost, float $expectedQuantity): array
    {
        return $this->adjustInternal($item, $cost, $reason, $expectedCost, $expectedQuantity);
    }

    private function adjustInternal(Product $item, float $cost, string $reason, ?float $expectedCost, float $expectedQuantity, ?string $blindSnapshot = null): array
    {
        abort_unless(self::canAdjust($item), 403);
        if ($blindSnapshot !== null) abort_unless(self::canAdjustRestrictedStock($item), 403);

        $reason = trim($reason) ?: 'Manual average cost update';
        if (! is_finite($cost) || $cost < 0 || $cost > 999999.9999 || mb_strlen($reason) > 500) {
            throw new RuntimeException('Enter a valid nonnegative cost and an optional note (up to 500 characters).');
        }
        $cost = round($cost, 4);

        return DB::transaction(function () use ($item, $cost, $reason, $expectedCost, $expectedQuantity, $blindSnapshot) {
            [$stocks, $lots, $item] = $this->lockedSnapshot($item);
            $visible = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());
            if ($blindSnapshot === null) {
                abort_if($visible !== null && $stocks->contains(fn ($stock) => (float) $stock->quantity != 0
                    && ! in_array((int) $stock->inventory_location_id, $visible, true)), 403,
                    'This item has stock in a restricted location. Ask the owner to adjust its average cost.');
            } elseif (! hash_equals($blindSnapshot, $this->snapshotFingerprint($stocks, $lots, $item))) {
                throw new RuntimeException('Stock or cost changed since you opened this form. Reopen it and review the new values.');
            }
            $quantity = round((float) $stocks->sum('quantity'), 2);
            $old = $item->costBasis();
            if ($blindSnapshot === null && ($quantity !== round($expectedQuantity, 2) || ($old === null) !== ($expectedCost === null)
                || ($old !== null && abs($old - $expectedCost) > 0.00005))) {
                throw new RuntimeException('Stock or cost changed since you opened this form. Reopen it and review the new values.');
            }
            if ($quantity < 0 || $stocks->contains(fn ($stock) => (float) $stock->quantity < 0)) {
                throw new RuntimeException($blindSnapshot === null ? 'Resolve negative location counts before adjusting cost.' : 'Stock needs reconciliation. Ask the owner to review before correcting average cost.');
            }
            $covered = round((float) $lots->sum('remaining_quantity'), 2);
            if ($covered > $quantity) {
                throw new RuntimeException($blindSnapshot === null ? 'Lot quantities exceed stock on hand. Reconcile inventory before adjusting cost.' : 'Stock needs reconciliation. Ask the owner to review before correcting average cost.');
            }
            $before = $lots->map(fn ($lot) => ['id' => $lot->id, 'remaining_quantity' => (float) $lot->remaining_quantity,
                'unit_cost' => (float) $lot->unit_cost])->all();

            // Revalue only lots still on hand. Historical movements and depleted lots remain untouched.
            foreach ($lots as $lot) {
                $lot->update(['unit_cost' => $cost]);
            }
            $gap = round($quantity - $covered, 2);
            $newLot = null;
            if ($gap > 0) {
                $newLot = app(InventoryLotService::class)->open($item, $gap, $cost, [
                    'source' => InventoryLot::SOURCE_ADJUSTMENT, 'received_by' => auth()->id(),
                ]);
            }
            // Sold-out products have no active lots. Update the saved receipt reference.
            if ($quantity === 0.0) {
                $item->update(['unit_cost' => $cost, 'average_cost' => $cost]);
            } else {
                app(InventoryLotService::class)->recompute($item);
            }

            $summary = ['previous_cost' => $old, 'new_cost' => $cost, 'quantity' => $quantity,
                'previous_value' => $old === null ? null : round($old * $quantity, 2),
                'new_value' => round($cost * $quantity, 2), 'reason' => $reason,
                'lots_before' => $before, 'added_coverage_lot_id' => $newLot?->id];
            // Activity logs are visible to operational admins. Record the protected
            // change without leaking restricted stock quantities or values.
            $audit = $blindSnapshot === null ? $summary : [
                'previous_cost' => $old, 'new_cost' => $cost, 'reason' => $reason,
                'restricted_stock_correction' => true,
            ];
            activity('inventory')->performedOn($item)->causedBy(auth()->user())
                ->event('average_cost_adjusted')->withProperties($audit)->log('Inventory average cost adjusted');
            return $summary;
        }, 3);
    }
}
