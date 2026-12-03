<?php

namespace App\Console\Commands;

use App\Models\InventoryLot;
use App\Models\InventoryStock;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillInventoryLots extends Command
{
    protected $signature = 'inventory:backfill-lots
        {--sku= : Limit to one exact SKU}
        {--cost= : Confirmed unit cost for uncovered stock (requires --sku)}
        {--use-list-cost : Explicitly accept the independent list unit cost for uncovered stock}
        {--apply : Apply the previewed corrections}';

    protected $description = 'Reconcile current stock cost coverage and weighted averages without rewriting receipt history';

    private function plan(Product $product): array
    {
        $onHand = round((float) InventoryStock::withoutGlobalScope('streamerLocationOverride')
            ->where('inventory_item_id', $product->id)->sum('quantity'), 2);
        $lots = InventoryLot::where('product_id', $product->id)
            ->where('status', InventoryLot::STATUS_ACTIVE)->where('remaining_quantity', '>', 0)
            ->orderBy('id')->get();
        $covered = round((float) $lots->sum('remaining_quantity'), 2);
        $value = (float) $lots->sum(fn ($lot) => (float) $lot->remaining_quantity * (float) $lot->unit_cost);
        $gap = round($onHand - $covered, 2);
        $cost = null;
        $source = 'Needs verified purchase cost';
        if ($this->option('cost') !== null) {
            $cost = (float) $this->option('cost');
            $source = 'Operator-confirmed cost';
        } elseif ($this->option('use-list-cost') && (float) $product->unit_cost > 0) {
            $cost = (float) $product->unit_cost;
            $source = 'Operator-authorized list cost estimate';
        }
        // Do not guess which historical receipts survived when coverage exceeds stock.
        if ($gap < 0) $source = 'Excess lot coverage: review separately';
        if ($gap === 0.0) $source = 'Fully covered';
        $after = $onHand > 0 && ($gap === 0.0 || ($gap > 0 && $cost !== null))
            ? round(($value + max(0, $gap) * ($cost ?? 0)) / $onHand, 4) : null;

        return compact('onHand', 'covered', 'gap', 'cost', 'source', 'after');
    }

    public function handle(): int
    {
        if (config('inventory-costing.fifo', false)) {
            $this->error('Legacy lot backfill is disabled under FIFO. Reconcile verified location balances.');
            return self::FAILURE;
        }
        $sku = $this->option('sku');
        $cost = $this->option('cost');
        if ($cost !== null && (!$sku || !is_numeric($cost) || !is_finite((float) $cost) || (float) $cost < 0 || (float) $cost > 99999999)) {
            $this->error('--cost requires an exact --sku and a valid non-negative unit cost.');
            return self::FAILURE;
        }
        $query = Product::query()->when($sku, fn ($q) => $q->where('sku', $sku));
        if ($sku && (clone $query)->count() !== 1) {
            $this->error('SKU must identify exactly one product.');
            return self::FAILURE;
        }

        $rows = [];
        $query->orderBy('id')->chunkById(200, function ($products) use (&$rows, $sku) {
            foreach ($products as $product) {
                $p = $this->plan($product);
                if (!$sku && $p['onHand'] <= 0) continue;
                if (!$sku && $p['gap'] === 0.0 && $p['after'] !== null && abs((float) $product->average_cost - $p['after']) < 0.00005) continue;
                $rows[] = ['id' => $product->id, 'sku' => $product->sku, 'name' => $product->name,
                    'before' => $product->average_cost, 'list' => $product->unit_cost] + $p;
            }
        });
        $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 4);
        $this->table(['SKU', 'Product', 'On hand', 'Costed', 'Gap', 'List cost', 'Avg now', 'Gap cost', 'Avg after', 'Basis'],
            array_map(fn ($r) => [$r['sku'], $r['name'], $r['onHand'], $r['covered'], $r['gap'], $money($r['list']), $money($r['before']), $money($r['cost']), $money($r['after']), $r['source']], $rows));
        if (!$this->option('apply')) {
            $this->info('DRY RUN — no database changes. Unresolved rows are never automatically priced using the current average.');
            return self::SUCCESS;
        }
        $ready = array_filter($rows, fn ($r) => $r['after'] !== null && $r['onHand'] > 0);
        if (!$ready) {
            $this->warn('No safe corrections available. Supply a confirmed cost for an exact SKU or explicitly authorize list-cost estimates.');
            return self::SUCCESS;
        }
        if (!$this->confirm(count($ready).' product(s) will be reconciled. Continue?', false)) return self::SUCCESS;
        $fixed = 0;
        foreach ($ready as $row) {
            $changed = DB::transaction(function () use ($row) {
                // Match the intake lock order: stock first, then cost lots and product.
                InventoryStock::withoutGlobalScope('streamerLocationOverride')->where('inventory_item_id', $row['id'])->orderBy('id')->lockForUpdate()->get();
                InventoryLot::where('product_id', $row['id'])->orderBy('id')->lockForUpdate()->get();
                $product = Product::lockForUpdate()->findOrFail($row['id']);
                $p = $this->plan($product);
                foreach (['onHand', 'covered', 'gap', 'cost', 'after'] as $key) {
                    if ($p[$key] !== $row[$key]) return false;
                }
                if ($p['after'] === null || $p['onHand'] <= 0) return false;
                if ($p['gap'] > 0) {
                    InventoryLot::create([
                        'product_id' => $product->id, 'quantity' => $p['gap'], 'remaining_quantity' => $p['gap'],
                        'unit_cost' => $p['cost'], 'source' => InventoryLot::SOURCE_SYNTHETIC,
                        'status' => InventoryLot::STATUS_ACTIVE, 'received_at' => now(),
                    ]);
                }
                $product->forceFill(['average_cost' => $p['after']])->save();
                return true;
            });
            if ($changed) $fixed++;
            else $this->warn('Skipped '.$row['sku'].' because stock or costs changed since preview.');
        }
        $this->info("Reconciled {$fixed} product(s); no physical stock quantities or historical receipts changed.");
        return self::SUCCESS;
    }
}
