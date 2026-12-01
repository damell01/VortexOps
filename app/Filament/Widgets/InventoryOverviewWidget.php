<?php

namespace App\Filament\Widgets;

use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryStock;
use App\Models\Streamer;
use App\Support\ChannelContext;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

class InventoryOverviewWidget extends BaseWidget
{
    protected static bool $isLazy = true;
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $visible = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());
        $cacheKey = 'widget:inventory_overview:' . (ChannelContext::currentId() ?? 'all')
            . ':locations:' . ($visible === null ? 'all' : sha1(json_encode($visible)));

        [$totalQty, $totalItems, $lowStockCount, $activeLocations, $activeStreamers, $inventoryValue] =
            Cache::remember($cacheKey, 300, function () use ($visible) {
                $inventoryValue = \Illuminate\Support\Facades\DB::table('inventory_stock')
                    ->join('products', 'inventory_stock.inventory_item_id', '=', 'products.id')
                    ->whereNull('products.deleted_at')
                    ->when($visible !== null, fn ($q) => $q->whereIn('inventory_stock.inventory_location_id', $visible))
                    ->whereNotNull('products.average_cost')
                    ->where('products.average_cost', '>', 0)
                    ->when(ChannelContext::isScoped(), fn ($q) => $q
                        ->join('inventory_locations', 'inventory_locations.id', '=', 'inventory_stock.inventory_location_id')
                        ->where('inventory_locations.whatnot_channel_id', ChannelContext::currentId()))
                    ->selectRaw('SUM(inventory_stock.quantity * COALESCE(' . \App\Models\Product::costBasisSql() . ', 0)) as total_value')
                    ->value('total_value') ?? 0;

                return [
                    InventoryStock::query()->inChannelContext()->sum('quantity'),
                    \App\Filament\Resources\InventoryItemResource::getEloquentQuery()->where('is_active', true)
                        ->when(ChannelContext::isScoped(), fn ($q) => $q->whereHas('stock.location', fn ($q2) =>
                            $q2->where('whatnot_channel_id', ChannelContext::currentId())
                        ))
                        ->count(),
                    InventoryItem::whereNotNull('reorder_level')
                        ->where('is_active', true)
                        ->whereExists(fn ($q) => $q->selectRaw('1')
                            ->from('inventory_stock')
                            ->whereColumn('inventory_stock.inventory_item_id', 'products.id')
                            ->when($visible !== null, fn ($q) => $q->whereIn('inventory_stock.inventory_location_id', $visible))
                            ->when(ChannelContext::isScoped(), fn ($q2) => $q2
                                ->join('inventory_locations', 'inventory_locations.id', '=', 'inventory_stock.inventory_location_id')
                                ->where('inventory_locations.whatnot_channel_id', ChannelContext::currentId()))
                            ->groupBy('inventory_stock.inventory_item_id')
                            ->havingRaw('SUM(inventory_stock.quantity) <= products.reorder_level'))
                        ->count(),
                    InventoryLocation::visibleTo()->where('status', 'active')->inChannelContext()->count(),
                    Streamer::where('status', 'active')->inChannelContext()->count(),
                    (float) $inventoryValue,
                ];
            });

        return [
            Stat::make('Total Units in Stock', number_format($totalQty, 0))
                ->description('Across visible locations')
                ->icon('heroicon-o-archive-box')
                ->color('success'),

            Stat::make('Active SKUs', $totalItems)
                ->description('Tracked inventory items')
                ->icon('heroicon-o-tag')
                ->color('primary'),

            Stat::make('Low Stock Alerts', $lowStockCount)
                ->description($lowStockCount > 0 ? 'Items at or below reorder level' : 'All items well stocked')
                ->icon('heroicon-o-exclamation-triangle')
                ->color($lowStockCount > 0 ? 'danger' : 'success'),

            Stat::make('Active Locations', $activeLocations)
                ->description("{$activeStreamers} active streamer(s)")
                ->icon('heroicon-o-map-pin')
                ->color('info'),

            Stat::make('Inventory Value (WAC)', '$' . number_format($inventoryValue, 2))
                ->description('Total value at weighted average cost')
                ->icon('heroicon-o-currency-dollar')
                ->color('warning'),
        ];
    }
}
