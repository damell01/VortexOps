<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryMovement;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Recently deleted inventory: deleted products and stock resets, by date, with
 * a way back.
 *
 * Nothing here is new data. Products are soft-deleted, and every unit removed
 * (by a delete write-off or a count reset) is an inventory movement holding its
 * location, before/after quantities and the per-unit cost it took out of the
 * lots. Restoring adds those units back at that cost — it never overwrites a
 * count that has changed since — and leaves a movement tagged
 * `inventory_restore` naming what it undid, so nothing is restored twice.
 */
class InventoryRecentlyDeleted
{
    public const RESTORE_REFERENCE = 'inventory_restore';
    public const DELETE_REFERENCE = 'inventory_delete';
    public const RESET_REFERENCE = 'inventory_reset';
    /** How delete write-offs were worded before they were tagged with DELETE_REFERENCE. */
    public const LEGACY_DELETE_REASON = 'Written off — item deleted';

    public function __construct(private InventoryService $inventory, private InventoryItemDeleter $deleter) {}

    public static function canView(?User $user): bool
    {
        return \App\Filament\Resources\InventoryItemResource::canDeleteAny() || InventoryCountReset::canReset($user);
    }

    /** Deleted products, newest first, deleted on or after $since. */
    public function deletedItems(Carbon $since, string $search = '', int $limit = 200): Collection
    {
        $items = InventoryItem::onlyTrashed()
            ->where('deleted_at', '>=', $since)
            ->when(trim($search) !== '', function ($q) use ($search) {
                $term = '%'.trim($search).'%';
                $q->where(fn ($w) => $w->where('name', 'like', $term)->orWhere('sku', 'like', $term));
            })
            ->orderByDesc('deleted_at')
            ->limit($limit)
            ->get(['id', 'name', 'sku', 'deleted_at']);

        $locations = InventoryLocation::query()->pluck('name', 'id');

        return $items->map(function (InventoryItem $item) use ($locations) {
            $writeOffs = $this->writeOffsFor($item);

            return [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'deleted_at' => $item->deleted_at,
                'units' => (float) $writeOffs->sum('quantity'),
                'by_location' => $writeOffs->groupBy('from_location_id')
                    ->map(fn ($rows, $locationId) => ['location' => $locations[$locationId] ?? 'Removed location', 'units' => (float) $rows->sum('quantity')])
                    ->values()->all(),
            ];
        });
    }

    /** The stock a product's deletion wrote off: the removals made just before it was deleted. */
    public function writeOffsFor(InventoryItem $item): Collection
    {
        if (! $item->deleted_at) return collect();

        return InventoryMovement::withoutGlobalScopes()
            ->where('inventory_item_id', $item->id)
            ->whereNotNull('from_location_id')
            ->where('quantity', '>', 0)
            ->where(fn ($q) => $q->where('reference_type', self::DELETE_REFERENCE)
                ->orWhere('reason', 'like', self::LEGACY_DELETE_REASON.'%'))
            // The write-off runs in the same transaction, just before the delete.
            ->whereBetween('created_at', [$item->deleted_at->copy()->subMinutes(10), $item->deleted_at->copy()->addMinute()])
            ->orderBy('id')
            ->get(['id', 'inventory_item_id', 'from_location_id', 'quantity', 'reference_unit_cost', 'created_at']);
    }

    /**
     * Bring deleted products back; with $withStock, put each location's
     * written-off stock back too.
     *
     * @return array{restored:int, units:float, skipped:array<int,string>}
     */
    public function restoreItems(array $ids, bool $withStock): array
    {
        abort_unless(\App\Filament\Resources\InventoryItemResource::canDeleteAny(), 403);

        $restored = 0; $units = 0.0; $skipped = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            DB::transaction(function () use ($id, $withStock, &$restored, &$units, &$skipped) {
                $item = InventoryItem::onlyTrashed()->lockForUpdate()->find($id);
                if (! $item) return; // already restored by someone else
                $writeOffs = $withStock ? $this->writeOffsFor($item) : collect();
                $marker = 'Restored with deleted item #'.$item->id.' (deleted '.$item->deleted_at->toDateTimeString().')';

                $this->deleter->restore($item->id);
                $restored++;

                if ($writeOffs->isEmpty() || $this->alreadyRestored($marker)) return;
                $item = InventoryItem::find($item->id);
                foreach ($writeOffs as $row) {
                    $units += $this->putBack($item, (int) $row->from_location_id, (float) $row->quantity, $row->reference_unit_cost, $marker, $skipped);
                }
            });
        }

        return ['restored' => $restored, 'units' => $units, 'skipped' => array_values(array_unique($skipped))];
    }

    /** Stock resets on or after $since, one row per reset, newest first. */
    public function resets(Carbon $since): Collection
    {
        $locations = InventoryLocation::query()->pluck('name', 'id');

        return InventoryMovement::withoutGlobalScopes()
            ->where('reference_type', self::RESET_REFERENCE)
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (InventoryMovement $m) => $this->resetId($m->reason) ?? 'movement-'.$m->id)
            ->map(function (Collection $rows, string $resetId) use ($locations) {
                $first = $rows->sortBy('id')->first();
                $removed = $rows->whereNotNull('from_location_id');

                return [
                    'id' => $resetId,
                    'at' => $first->created_at,
                    // The business day it happened on, for "undo from this day on".
                    'day' => \App\Support\BusinessTime::local($first->created_at)->toDateString(),
                    'scope' => str_starts_with((string) $first->reason, 'All-stock') ? 'All stock' : 'Selected stock',
                    'reason' => $this->resetReason($first->reason),
                    'by' => $first->created_by ? (User::find($first->created_by)?->name ?? 'Someone') : 'System',
                    'products' => $rows->pluck('inventory_item_id')->unique()->count(),
                    'units' => (float) $removed->sum('quantity'),
                    'locations' => $rows->map(fn ($m) => $locations[$m->from_location_id ?? $m->to_location_id] ?? null)->filter()->unique()->values()->all(),
                    'undone' => $this->alreadyRestored($this->undoMarker($resetId)),
                    'undoable' => $removed->isNotEmpty() && ! str_starts_with($resetId, 'movement-'),
                ];
            })
            ->sortByDesc('at')
            ->values();
    }

    /**
     * Undo a stock reset: add back every unit it removed, at the location and
     * cost it was removed from. Products deleted since are skipped.
     *
     * @return array{units:float, rows:int, skipped:array<int,string>}
     */
    public function undoReset(User $actor, string $resetId): array
    {
        abort_unless(InventoryCountReset::canReset($actor), 403);
        if (! preg_match('/^[0-9a-f-]{36}$/i', $resetId)) abort(404);

        return DB::transaction(function () use ($resetId) {
            $marker = $this->undoMarker($resetId);
            if ($this->alreadyRestored($marker)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['reset' => 'This reset has already been undone.']);
            }

            $rows = InventoryMovement::withoutGlobalScopes()
                ->where('reference_type', self::RESET_REFERENCE)
                ->where('reason', 'like', '%reset '.$resetId.':%')
                ->whereNotNull('from_location_id')
                ->where('quantity', '>', 0)
                ->orderBy('id')->lockForUpdate()->get();
            if ($rows->isEmpty()) abort(404);

            $units = 0.0; $count = 0; $skipped = [];
            $items = InventoryItem::whereKey($rows->pluck('inventory_item_id')->unique())->get()->keyBy('id');
            foreach ($rows as $row) {
                $item = $items->get($row->inventory_item_id);
                if (! $item) { $skipped[] = 'A product deleted since the reset was skipped — restore it first.'; continue; }
                $added = $this->putBack($item, (int) $row->from_location_id, (float) $row->quantity, $row->reference_unit_cost, $marker, $skipped);
                if ($added > 0) { $units += $added; $count++; }
            }

            return ['units' => $units, 'rows' => $count, 'skipped' => array_values(array_unique($skipped))];
        });
    }

    /**
     * Rewind resets to a day: undo every reset still in place that was made on
     * $day (business time) or later, all or nothing.
     *
     * @return array{resets:int, units:float, skipped:array<int,string>}
     */
    public function undoResetsFrom(User $actor, string $day): array
    {
        abort_unless(InventoryCountReset::canReset($actor), 403);
        $from = Carbon::createFromFormat('!Y-m-d', $day, \App\Support\BusinessTime::zone());
        abort_if($from === false, 404);

        $targets = $this->resets($from->copy()->utc())
            ->filter(fn (array $reset) => $reset['undoable'] && ! $reset['undone']);

        return DB::transaction(function () use ($actor, $targets) {
            $count = 0; $units = 0.0; $skipped = [];
            foreach ($targets as $reset) {
                $result = $this->undoReset($actor, $reset['id']);
                $count++;
                $units += $result['units'];
                $skipped = array_merge($skipped, $result['skipped']);
            }

            return ['resets' => $count, 'units' => $units, 'skipped' => array_values(array_unique($skipped))];
        });
    }

    /** Add $quantity back at a location, at the cost it left at. Returns the units added. */
    private function putBack(InventoryItem $item, int $locationId, float $quantity, mixed $unitCost, string $marker, array &$skipped): float
    {
        $location = InventoryLocation::find($locationId);
        if (! $location) { $skipped[] = 'A location that no longer exists was skipped.'; return 0.0; }

        $cost = $unitCost !== null ? (float) $unitCost : $item->costBasis();
        if ($cost === null) { $skipped[] = $item->name.' has no recorded cost, so its stock was not put back.'; return 0.0; }

        $movement = $this->inventory->adjustStockBy($item, $location, $quantity, $marker, $cost);
        if ($movement->exists) $movement->forceFill(['reference_type' => self::RESTORE_REFERENCE])->saveQuietly();

        return $quantity;
    }

    private function alreadyRestored(string $marker): bool
    {
        return InventoryMovement::withoutGlobalScopes()
            ->where('reference_type', self::RESTORE_REFERENCE)
            ->where('reason', $marker)
            ->exists();
    }

    private function undoMarker(string $resetId): string
    {
        return 'Undo stock reset '.$resetId;
    }

    private function resetId(?string $reason): ?string
    {
        return preg_match('/reset ([0-9a-f-]{36}):/i', (string) $reason, $m) ? strtolower($m[1]) : null;
    }

    private function resetReason(?string $reason): string
    {
        return preg_match('/reset [0-9a-f-]{36}: (.*)$/is', (string) $reason, $m) ? trim($m[1]) : (string) $reason;
    }
}
