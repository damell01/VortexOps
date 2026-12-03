<?php

namespace App\Console\Commands;

use App\Models\InventoryLot;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Services\InventoryLotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RestoreInventoryLots extends Command
{
    protected $signature = 'inventory:restore-lots {sku} {lots* : Verified depleted receipt IDs} {--apply : Restore verified original balances}';
    protected $description = 'Restore explicitly verified fully depleted receipts to cover existing uncosted stock; never change physical stock';

    public function handle(InventoryLotService $service): int
    {
        $sku = $this->argument('sku');
        $ids = $this->argument('lots');
        if (count(array_unique($ids)) !== count($ids) || collect($ids)->contains(fn ($id) => !ctype_digit($id) || (int) $id <= 0)) {
            $this->error('Supply distinct positive receipt IDs.');
            return self::FAILURE;
        }

        $plan = function () use ($sku, $ids) {
            $product = Product::where('sku', $sku)->sole();
            $stock = InventoryStock::withoutGlobalScope('streamerLocationOverride')->where('inventory_item_id', $product->id)->orderBy('id')->lockForUpdate()->get();
            $all = InventoryLot::where('product_id', $product->id)->orderBy('id')->lockForUpdate()->get();
            $product = Product::lockForUpdate()->findOrFail($product->id);
            $selected = $all->whereIn('id', $ids);
            if ($selected->count() !== count($ids) || $selected->contains(fn ($lot) => $lot->status !== InventoryLot::STATUS_DEPLETED || (float) $lot->remaining_quantity !== 0.0 || (float) $lot->quantity <= 0 || $lot->source !== InventoryLot::SOURCE_RECEIVED)) {
                throw new \RuntimeException('Every selected lot must be a fully depleted original receipt belonging to this product.');
            }
            $active = $all->where('status', InventoryLot::STATUS_ACTIVE);
            $onHand = (float) $stock->sum('quantity');
            $covered = (float) $active->sum('remaining_quantity');
            $restore = (float) $selected->sum('quantity');
            if ($stock->contains(fn ($row) => (float) $row->quantity < 0) || abs($onHand - $covered - $restore) > 0.005) {
                throw new \RuntimeException('Selected receipts must exactly cover the existing stock gap.');
            }
            $value = $active->sum(fn ($lot) => (float) $lot->remaining_quantity * (float) $lot->unit_cost) + $selected->sum(fn ($lot) => (float) $lot->quantity * (float) $lot->unit_cost);
            return [$product, $selected, $onHand, $covered, $value];
        };

        try {
            [$product, $selected, $onHand, $covered, $value] = DB::transaction($plan);
            $this->table(['Receipt', 'Quantity', 'Unit cost', 'Received'], $selected->map(fn ($lot) => [$lot->id, $lot->quantity, $lot->unit_cost, $lot->received_at])->values()->all());
            $this->info(sprintf('On hand: %.2f; covered: %.2f; corrected average: %.4f; corrected value: %.2f', $onHand, $covered, $value / $onHand, $value));
            if (!$this->option('apply')) {
                $this->info('DRY RUN — no database changes.');
                return self::SUCCESS;
            }
            if (!$this->confirm('Confirm these exact receipts represent the stock that was restored?', false)) return self::SUCCESS;
            $snapshot = $selected->map(fn ($lot) => $lot->getAttributes())->all();
            DB::transaction(function () use ($plan, $service, $snapshot, $onHand, $covered, $value) {
                [$product, $selected, $qty, $coverage, $newValue] = $plan();
                if ($selected->map(fn ($lot) => $lot->getAttributes())->all() !== $snapshot || $qty !== $onHand || $coverage !== $covered || $newValue !== $value) throw new \RuntimeException('Inventory changed since preview.');
                foreach ($selected as $lot) {
                    $service->restoreAllocation($product, ['lot_id' => $lot->id, 'unit_cost' => $lot->unit_cost], (float) $lot->quantity);
                }
                activity()->performedOn($product)->withProperties(['restored_receipts' => $selected->pluck('id')->all(), 'quantity' => $qty - $coverage, 'value' => $newValue])->log('Verified inventory receipt balances restored');
            }, 3);
            $this->info('Original receipt balances restored. Physical stock unchanged.');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
