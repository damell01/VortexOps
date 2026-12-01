<?php

namespace Tests\Feature\Inventory;

use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\User;
use App\Services\InventoryAverageCostAdjustment;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryAverageCostAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_correction_preserves_stock_and_movements_and_future_receipts_use_corrected_cost(): void
    {
        $this->enableAdminModules();
        $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));
        $item = InventoryItem::create(['name' => 'Cost correction test', 'is_active' => true]);
        $location = InventoryLocation::create(['name' => 'Main Warehouse', 'type' => 'main_storage', 'status' => 'active']);
        $service = app(InventoryService::class);
        $service->addStock($item, $location, 100, 'opening', 'Original receipt', 20);
        $movementCount = InventoryMovement::where('inventory_item_id', $item->id)->count();
        $result = app(InventoryAverageCostAdjustment::class)->adjust($item, 15, 'Verified invoice', 20, 100);
        $this->assertEquals(15, $item->fresh()->costBasis());
        $this->assertEquals(100, $item->fresh()->totalQuantity());
        $this->assertEquals(1500, $result['new_value']);
        $this->assertSame($movementCount, InventoryMovement::where('inventory_item_id', $item->id)->count());
        $this->assertDatabaseHas('activity_log', ['event' => 'average_cost_adjusted', 'subject_id' => $item->id]);
        $service->addStock($item->fresh(), $location, 100, 'opening', 'Next receipt', 25);
        $this->assertEquals(20, $item->fresh()->costBasis());
        $this->assertEquals(200, $item->fresh()->totalQuantity());
    }

    public function test_stale_preview_cannot_overwrite_a_new_receipt(): void
    {
        $this->enableAdminModules();
        $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));
        $item = InventoryItem::create(['name' => 'Stale correction test', 'is_active' => true]);
        $location = InventoryLocation::create(['name' => 'Main Warehouse', 'type' => 'main_storage', 'status' => 'active']);
        app(InventoryService::class)->addStock($item, $location, 10, 'opening', 'Receipt', 20);
        try {
            app(InventoryAverageCostAdjustment::class)->adjust($item, 15, 'Correction', 20, 5);
            $this->fail('Expected stale preview rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('changed since', $e->getMessage());
        }
        $this->assertEquals(20, $item->fresh()->costBasis());
        $this->assertEquals(10, $item->fresh()->totalQuantity());
        $this->assertEquals(20, InventoryLot::where('product_id', $item->id)->value('unit_cost'));
    }
}
