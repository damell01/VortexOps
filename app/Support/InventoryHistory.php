<?php

namespace App\Support;

use App\Filament\Resources\InventoryItemResource;
use App\Models\InventoryMovement;
use Filament\Actions\Action;

class InventoryHistory
{
    public static function action(): Action
    {
        return Action::make('itemHistory')
            ->label('Item history')->icon('heroicon-o-clock')
            ->modalWidth('7xl')->modalHeading('Stock history')
            ->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalContent(fn (array $arguments, $record = null) => view('filament.components.inventory-history', self::data((int) ($record?->id ?? ($arguments['item'] ?? 0)))));
    }

    public static function data(int $itemId): array
    {
                abort_unless(InventoryItemResource::canAccess(), 403);
                $item = InventoryItemResource::getEloquentQuery()
                    ->findOrFail($itemId);
                $query = InventoryMovement::query()->where('inventory_item_id', $item->id)
                    ->with(['fromLocation', 'toLocation', 'createdByUser', 'lot']);
                $locations = InventoryVisibility::locationIdsFor(auth()->user());
                if ($locations !== null) {
                    $query->where(fn ($q) => $q->whereIn('from_location_id', $locations)
                        ->orWhereIn('to_location_id', $locations));
                }
                return [
                    'item' => $item, 'movements' => $query->latest('id')->limit(100)->get()->each(function ($movement) use ($locations) {
                        if ($locations === null) return;
                        if (!in_array((int) $movement->from_location_id, $locations, true)) $movement->setRelation('fromLocation', null);
                        if (!in_array((int) $movement->to_location_id, $locations, true)) $movement->setRelation('toLocation', null);
                        $movement->reason = null;
                    }),
                ];
    }
}
