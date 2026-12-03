<?php

namespace Tests\Feature\Inventory;

use App\Console\Commands\SyncInventoryLots;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryLot;
use App\Models\InventoryStock;
use App\Services\InventoryCostService;
use App\Services\InventoryLotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Average cost is the average of what is on hand, never of everything ever received. */
class OnHandAverageCostTest extends TestCase
{
    use RefreshDatabase;

    private InventoryLocation $shelf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shelf = InventoryLocation::create(['name' => 'Main Warehouse', 'type' => 'main_storage', 'status' => 'active']);
    }

    private function item(): InventoryItem
    {
        return InventoryItem::create(['name' => 'Hobby box', 'unit_cost' => 80, 'sale_price' => 150, 'is_active' => true]);
    }

    private function wave(InventoryItem $item, float $qty, float $cost, string $when): InventoryLot
    {
        return InventoryLot::create(['product_id' => $item->id, 'quantity' => $qty, 'remaining_quantity' => $qty, 'unit_cost' => $cost,
            'status' => InventoryLot::STATUS_ACTIVE, 'source' => InventoryLot::SOURCE_RECEIVED, 'received_at' => $when]);
    }

    private function onHand(InventoryItem $item, float $qty): void
    {
        InventoryStock::updateOrCreate(['inventory_item_id' => $item->id, 'inventory_location_id' => $this->shelf->id], ['quantity' => $qty]);
    }

    public function test_average_consumes_proportionally_and_restores_original_lots(): void
    {
        $lots = app(InventoryLotService::class);
        $item = $this->item();
        $first = $this->wave($item, 10, 100, '2026-11-01');
        $second = $this->wave($item, 10, 50, '2026-11-10');
        $lots->recompute($item);
        $allocations = null;
        $this->assertEquals(75.0, $lots->consume($item, 5, $allocations));
        $this->assertEqualsWithDelta(75.0, (float) $item->fresh()->average_cost, 0.0001);
        $this->assertEquals(7.5, (float) $first->fresh()->remaining_quantity);
        $this->assertEquals(7.5, (float) $second->fresh()->remaining_quantity);
        $this->assertEquals($first->id, $allocations[0]['lot_id']);
        $lots->restoreAllocation($item, $allocations[0], 1);
        $lots->restoreAllocation($item, $allocations[1], 1);
        $this->assertEquals(8.5, (float) $first->fresh()->remaining_quantity);
        $this->assertEqualsWithDelta(75.0, (float) $item->fresh()->average_cost, 0.0001);
        $this->assertEquals(75.0, $lots->consume($item,  8, $allocations));
        $this->assertEquals(75.0, (float) $item->fresh()->average_cost);
        $this->assertEquals(4.5, (float) $first->fresh()->remaining_quantity);
        $this->assertEquals(4.5, (float) $second->fresh()->remaining_quantity);
    }

    public function test_average_transfer_preserves_product_cost_pool_and_sale_reverses(): void
    {
        $item = $this->item();
        $other = InventoryLocation::create(['name' => 'Other shelf', 'type' => 'main_storage', 'status' => 'active']);
        $service = app(\App\Services\InventoryService::class);
        $service->addStock($item, $this->shelf, 10, unitCost: 100, receivedAt: now()->subDays(10));
        $service->addStock($item, $this->shelf, 10, unitCost: 50, receivedAt: now()->subDays(5));
        $service->transferStock($item, $this->shelf, $other, 6);
        $this->assertEquals(75.0, (float) $item->fresh()->average_cost);
        $movement = $service->adjustStock($item, $other, 1, 'Show sale', 'show_sale', 'show', 987);
        $this->assertEquals(75.0, (float) $movement->reference_unit_cost);
        $this->assertEquals(75.0, (float) $item->fresh()->average_cost);
        $this->assertEquals(2.5, $movement->lot_allocations[0]['quantity']);
        $this->assertEquals(2.5, $movement->lot_allocations[1]['quantity']);
        $service->adjustStock($item, $other, 6, 'Show reversal', 'show_reversal', 'show', 987);
        $this->assertEquals(75.0, (float) $item->fresh()->average_cost);
    }

    public function test_sync_lots_reconciles_excess_proportionally(): void
    {
        $item = $this->item();
        $this->wave($item, 10, 100, '2026-11-01');
        $this->wave($item, 10, 50, '2026-11-10');
        $item->forceFill(['average_cost' => 75])->save();
        $this->onHand($item, 10); // stock was sold before lot tracking caught it

        $plan = SyncInventoryLots::plan();
        $this->assertCount(1, $plan);
        $this->assertEquals(10.0, $plan[0]['excess']);
        $this->assertEquals(75.0, $plan[0]['avg_after']);
        $this->assertEquals(75.0, (float) $item->fresh()->average_cost, 'the plan changes nothing');

        $this->artisan('inventory:sync-lots', ['--apply' => true])->assertSuccessful();
        $this->assertEquals(50.0, (float) $item->fresh()->average_cost);
        $this->assertEquals(10.0, (float) InventoryLot::where('product_id', $item->id)->sum('remaining_quantity'));
        $this->assertEquals(10.0, (float) InventoryStock::where('inventory_item_id', $item->id)->sum('quantity'), 'stock counts are never touched');
        $this->assertSame([], SyncInventoryLots::plan(), 'running it again changes nothing');
    }

    public function test_lowest_and_highest_recorded_are_real_unit_costs_not_vendor_averages(): void
    {
        $this->enableAdminModules();
        $this->actingAs(\App\Models\User::factory()->create(['email' => config('app.owner_email')]));
        $item = $this->item();
        $this->wave($item, 1, 50.13, '2026-11-17 17:02:00');
        $this->wave($item, 1, 12, '2026-11-17 17:03:00');
        app(InventoryLotService::class)->recompute($item);

        $metrics = \Livewire\Livewire::test(\App\Filament\Resources\InventoryItemResource\Pages\ViewInventoryItem::class, ['record' => $item])
            ->instance()->costMetrics;
        $this->assertEquals(12.0, $metrics['min_cost']);
        $this->assertEquals(50.13, $metrics['max_cost']);
        $this->assertEqualsWithDelta(31.065, $metrics['current_average_cost'], 0.001);
    }
}
