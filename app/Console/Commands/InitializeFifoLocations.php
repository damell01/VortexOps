<?php

namespace App\Console\Commands;

use App\Models\InventoryLot;
use App\Models\InventoryStock;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class InitializeFifoLocations extends Command
{
    protected $signature = 'inventory:initialize-fifo-locations {--manifest= : Verified JSON list of lot_id, location_id, quantity} {--apply : Write the verified location balances}';
    protected $description = 'Preview or initialize FIFO location balances without changing stock, receipt prices or valuation';

    public function handle(): int
    {
        if (config('inventory-costing.fifo', false)) {
            $this->error('Initialization requires FIFO to be disabled.');
            return self::FAILURE;
        }
        $manifest = [];
        if ($file = $this->option('manifest')) {
            try {
                $manifest = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($manifest) || !array_is_list($manifest)) throw new \RuntimeException('Expected a list.');
            } catch (\Throwable $e) {
                $this->error('Cannot read verified manifest: '.$e->getMessage());
                return self::FAILURE;
            }
        }

        try {
            $plan = DB::transaction(function () use ($manifest) {
                $stocks = InventoryStock::withoutGlobalScope('streamerLocationOverride')->orderBy('id')->lockForUpdate()->get();
                $lots = InventoryLot::where('status', InventoryLot::STATUS_ACTIVE)->where('remaining_quantity', '>', 0)
                    ->orderBy('id')->lockForUpdate()->get();
                $existing = DB::table('inventory_lot_locations')->lockForUpdate()->get();
                $stockByProduct = $stocks->groupBy('inventory_item_id');
                $lotByProduct = $lots->groupBy('product_id');
                $explicit = [];
                foreach ($manifest as $row) {
                    if (!is_array($row) || !isset($row['lot_id'], $row['location_id'], $row['quantity'])
                        || !is_numeric($row['quantity']) || !is_finite((float) $row['quantity'])
                        || (float) $row['quantity'] <= 0
                        || abs((float) $row['quantity'] - round((float) $row['quantity'], 2)) > 0.000001) {
                        throw new \RuntimeException('Invalid manifest quantity or identifiers.');
                    }
                    $lot = $lots->firstWhere('id', $row['lot_id']);
                    if (!$lot || !$stockByProduct->get($lot->product_id, collect())->contains('inventory_location_id', $row['location_id'])) {
                        throw new \RuntimeException('Manifest contains an unknown lot or unrelated stock location.');
                    }
                    $key = $row['lot_id'].':'.$row['location_id'];
                    if (isset($explicit[$key])) throw new \RuntimeException('Duplicate manifest lot/location.');
                    $explicit[$key] = ['lot_id' => (int) $row['lot_id'], 'location_id' => (int) $row['location_id'], 'quantity' => round((float) $row['quantity'], 2)];
                }

                $rows = [];
                $issues = [];
                foreach ($stockByProduct->keys()->merge($lotByProduct->keys())->unique() as $id) {
                    $stock = $stockByProduct->get($id, collect());
                    $receipts = $lotByProduct->get($id, collect());
                    $positive = $stock->filter(fn ($s) => (float) $s->quantity > 0);
                    if ($stock->contains(fn ($s) => (float) $s->quantity < 0)
                        || abs((float) $stock->sum('quantity') - (float) $receipts->sum('remaining_quantity')) > 0.005) {
                        $issues[] = "Product {$id}: quantity mismatch.";
                        continue;
                    }
                    $candidate = collect(array_values($explicit))->whereIn('lot_id', $receipts->pluck('id'))->values();
                    if ($candidate->isEmpty() && $positive->count() === 1) {
                        $candidate = $receipts->map(fn ($lot) => ['lot_id' => $lot->id, 'location_id' => $positive->first()->inventory_location_id, 'quantity' => (float) $lot->remaining_quantity]);
                    }
                    $valid = true;
                    foreach ($receipts as $lot) {
                        if (abs((float) $lot->remaining_quantity - (float) $candidate->where('lot_id', $lot->id)->sum('quantity')) > 0.005) $valid = false;
                    }
                    foreach ($stock as $s) {
                        if (abs((float) $s->quantity - (float) $candidate->where('location_id', $s->inventory_location_id)->sum('quantity')) > 0.005) $valid = false;
                    }
                    if (!$valid) {
                        $issues[] = "Product {$id}: provide verified lot allocations by location.";
                        continue;
                    }
                    $rows = array_merge($rows, $candidate->all());
                }
                if ($issues) return ['rows' => $rows, 'issues' => $issues, 'written' => false];
                if ($this->option('apply')) {
                    if ($existing->isNotEmpty()) throw new \RuntimeException('Location ledger already initialized. Do not overwrite historical allocations.');
                    if (!$this->confirm('Initialize only location balances? No stock or costs will change.', false)) return ['rows' => $rows, 'issues' => [], 'written' => false];
                    foreach (array_chunk($rows, 500) as $chunk) DB::table('inventory_lot_locations')->insert($chunk);
                    return ['rows' => $rows, 'issues' => [], 'written' => true];
                }
                return ['rows' => $rows, 'issues' => [], 'written' => false];
            }, 3);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->info(count($plan['rows']).' lot/location allocations.');
        foreach ($plan['issues'] as $issue) $this->warn($issue);
        $this->info($plan['written'] ? 'Location balances initialized; FIFO remains disabled.' : 'No database changes.');
        return $plan['issues'] ? self::FAILURE : self::SUCCESS;
    }
}
