<?php

namespace App\Services;

use App\Support\BusinessTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AccountingAllocations
{
    /** Call only after authorizing the report business. Allocation reference_id stores that business. */
    public static function rows(int $business, string $from, string $until): Collection
    {
        return DB::table('inventory_movements as m')
            ->leftJoin('products as p', 'p.id', '=', 'm.inventory_item_id')
            ->leftJoin('inventory_locations as l', 'l.id', '=', 'm.from_location_id')
            ->whereIn('m.reference_type', array_keys(InventoryService::ALLOCATIONS))
            ->where('m.reference_id', $business)
            ->where('m.created_at', '>=', Carbon::parse($from, BusinessTime::zone())->startOfDay()->utc())
            ->where('m.created_at', '<', Carbon::parse($until, BusinessTime::zone())->startOfDay()->addDay()->utc())
            ->orderBy('m.created_at')->orderBy('m.id')
            ->get(['m.created_at','m.reference_type','m.quantity','m.reference_unit_cost','m.reason','p.name as item','l.name as location'])
            ->map(function ($entry) {
                $category = InventoryService::ALLOCATIONS[$entry->reference_type];
                return [
                    'date' => BusinessTime::local($entry->created_at)->toDateString(),
                    'category' => $category,
                    'item' => $entry->item,
                    'location' => $entry->location,
                    'quantity' => $entry->quantity,
                    'unit_cost' => $entry->reference_unit_cost,
                    'amount' => $entry->reference_unit_cost === null ? null : round($entry->quantity * $entry->reference_unit_cost, 2),
                    'comment' => preg_replace('/^'.$category.'( — )?/', '', $entry->reason),
                ];
            });
    }

    public static function totals(Collection $rows): array
    {
        $totals = [];
        foreach (InventoryService::ALLOCATIONS as $key => $label) {
            $items = $rows->where('category', $label);
            $totals[$key] = $items->containsStrict('amount', null) ? null : round($items->sum('amount'), 2);
        }
        return $totals;
    }
}
