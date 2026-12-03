<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\InventoryLot;
use App\Models\InventoryStock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PreviewInventoryFifo extends Command
{
    protected $signature = 'inventory:preview-fifo {--all : Include reconciled products}';
    protected $description = 'Read-only prospective FIFO starting-balance and location readiness review';

    public function handle(): int
    {
        $rows = [];
        $blocked = 0;
        $checked = 0;
        $currentValue = 0.0;
        $lotValue = 0.0;
        Product::query()->select(['id', 'name', 'sku', 'average_cost'])->chunkById(250, function ($products) use (&$rows, &$blocked, &$checked, &$currentValue, &$lotValue) {
            $ids = $products->pluck('id');
            $stocks = InventoryStock::withoutGlobalScope('streamerLocationOverride')->whereIn('inventory_item_id', $ids)
                ->where('quantity', '>', 0)->get()->groupBy('inventory_item_id');
            $lots = InventoryLot::whereIn('product_id', $ids)->where('status', InventoryLot::STATUS_ACTIVE)
                ->where('remaining_quantity', '>', 0)->get()->groupBy('product_id');
            foreach ($products as $product) {
                $stock = $stocks->get($product->id, collect());
                $remaining = $lots->get($product->id, collect());
                $qty = (float) $stock->sum('quantity');
                $covered = (float) $remaining->sum('remaining_quantity');
                if ($qty == 0 && $covered == 0) continue;
                $checked++;
                $value = (float) $remaining->sum(fn ($lot) => (float) $lot->remaining_quantity * (float) $lot->unit_cost);
                $current = $qty * (float) $product->average_cost;
                $issues = [];
                if (abs($qty - $covered) > 0.005) $issues[] = 'Quantity mismatch';
                $balances = DB::table('inventory_lot_locations')->whereIn('lot_id', $remaining->pluck('id'))->get();
                foreach ($remaining as $lot) {
                    if (abs((float) $lot->remaining_quantity - (float) $balances->where('lot_id', $lot->id)->sum('quantity')) > 0.005) {
                        $issues[] = 'Uninitialized or mismatched lot balances'; break;
                    }
                }
                foreach ($stock as $s) {
                    if (abs((float) $s->quantity - (float) $balances->where('location_id', $s->inventory_location_id)->sum('quantity')) > 0.005) {
                        $issues[] = 'Location quantity mismatch'; break;
                    }
                }
                if ($balances->where('quantity', '>', 0)->contains(fn ($b) => !$stock->contains('inventory_location_id', $b->location_id))) $issues[] = 'Unmatched location';
                if ($qty > 0 && $covered > 0 && abs((float) $product->average_cost - $value / $covered) > 0.0001) $issues[] = 'Average mismatch';
                if ($issues) $blocked++;
                $currentValue += $current;
                $lotValue += $value;
                if ($issues || $this->option('all')) $rows[] = [$product->id, $product->sku, $qty, $covered, number_format((float) $product->average_cost, 4), number_format($current, 2), number_format($value, 2), implode('; ', $issues) ?: 'Ready'];
            }
        });
        $this->table(['ID', 'SKU', 'On hand', 'Lot qty', 'Avg now', 'Value now', 'Starting lot value', 'Review'], $rows);
        $this->info("Checked {$checked}; blocked {$blocked}. Existing value: ".number_format($currentValue, 2)."; lot value: ".number_format($lotValue, 2));
        $this->info('READ ONLY — no historical reconstruction, stock updates or valuation changes performed.');
        return $blocked ? self::FAILURE : self::SUCCESS;
    }
}
