<?php

namespace Tests\Feature\Inventory;

use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryServiceTest extends TestCase
{
    use RefreshDatabase;

    private InventoryService $service;
    private InventoryItem $item;
    private InventoryLocation $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(InventoryService::class);

        $user = User::factory()->create();
        $this->actingAs($user);

        $this->location = InventoryLocation::create(['name' => 'Main Storage', 'type' => 'main_storage', 'status' => 'active']);
        $this->item      = InventoryItem::create([
            'name'                  => 'Test Cards',
            'unit_cost'             => 5.00,
            'average_cost'          => 5.00,
            'total_units_received'  => 100,
            'is_active'             => true,
        ]);

        InventoryStock::create([
            'inventory_item_id'     => $this->item->id,
            'inventory_location_id' => $this->location->id,
            'quantity'              => 100,
        ]);

        // Backs the fixture's starting stock with a lot, the way the backfill
        // command does for pre-existing inventory — otherwise the weighted
        // average below would only see the lot this test itself adds.
        InventoryLot::create([
            'product_id'         => $this->item->id,
            'quantity'           => 100,
            'unit_cost'          => 5.00,
            'remaining_quantity' => 100,
            'source'             => InventoryLot::SOURCE_SYNTHETIC,
            'status'             => InventoryLot::STATUS_ACTIVE,
            'received_at'        => now()->subDay(),
        ]);
    }

    public function test_add_stock_without_unit_cost_leaves_average_cost_unchanged(): void
    {
        $movement = $this->service->addStock($this->item, $this->location, 50, 'opening', null);

        $this->item->refresh();
        $this->assertEquals(5.00, (float) $this->item->average_cost);
        $this->assertNull($movement->unit_cost);
        $this->assertEquals(5, (float) $movement->reference_unit_cost);
        $this->assertEquals(150, (float) InventoryLot::where('product_id', $this->item->id)->sum('remaining_quantity'));
        $this->assertEquals(150, (float) $this->item->total_units_received);
        $this->assertEquals(150, (float) InventoryStock::where('inventory_item_id', $this->item->id)->first()->quantity);
    }

    public function test_add_stock_with_unit_cost_updates_weighted_average_cost(): void
    {
        // Existing: 100 units @ $5. Restocking 100 units @ $9.
        $this->service->addStock($this->item, $this->location, 100, 'opening', null, 9.00);

        $this->item->refresh();
        // (100*5 + 100*9) / 200 = 7.00
        $this->assertEquals(7.0000, (float) $this->item->average_cost);
        $this->assertEquals(200, (float) $this->item->total_units_received);
    }

    public function test_restock_after_legacy_stockout_uses_only_the_new_receipt_cost(): void
    {
        InventoryStock::where('inventory_item_id', $this->item->id)->update(['quantity' => 0]);

        $this->service->addStock($this->item, $this->location, 20, 'opening', null, 9.00);

        $this->assertEquals(9.00, (float) $this->item->fresh()->average_cost);
        $this->assertEquals(20.00, (float) InventoryLot::where('product_id', $this->item->id)->sum('remaining_quantity'));
    }

    public function test_restock_weights_only_the_units_still_on_hand(): void
    {
        InventoryStock::where('inventory_item_id', $this->item->id)->update(['quantity' => 20]);

        $this->service->addStock($this->item, $this->location, 60, 'opening', null, 9.00);

        $this->assertEquals(8.00, (float) $this->item->fresh()->average_cost);
        $this->assertEquals(80.00, (float) InventoryLot::where('product_id', $this->item->id)->sum('remaining_quantity'));
    }

    public function test_add_stock_with_zero_unit_cost_does_not_update_average_cost(): void
    {
        $this->service->addStock($this->item, $this->location, 20, 'opening', null, 0.0);

        $this->item->refresh();
        $this->assertEquals(5.00, (float) $this->item->average_cost);
        $this->assertEquals(100, (float) $this->item->total_units_received);
    }

    public function test_add_stock_with_unit_cost_on_adjustment_does_not_update_average_cost(): void
    {
        // A unit_cost shouldn't be offered/applied for adjustment movements —
        // guard the service layer against it regardless of what the caller sends.
        $this->service->addStock($this->item, $this->location, 20, 'adjustment', null, 12.00);

        $this->item->refresh();
        $this->assertEquals(5.00, (float) $this->item->average_cost);
        $this->assertEquals(100, (float) $this->item->total_units_received);
    }

    public function test_add_stock_with_unit_cost_on_return_does_not_update_average_cost(): void
    {
        $this->service->addStock($this->item, $this->location, 20, 'return', null, 12.00);

        $this->item->refresh();
        $this->assertEquals(5.00, (float) $this->item->average_cost);
        $this->assertEquals(100, (float) $this->item->total_units_received);
    }

    public function test_add_stock_logs_movement_and_increments_quantity(): void
    {
        $movement = $this->service->addStock($this->item, $this->location, 30, 'opening', 'Test restock', 6.00);

        $this->assertInstanceOf(InventoryMovement::class, $movement);
        $this->assertEquals('opening', $movement->movement_type);
        $this->assertEquals(30, (float) $movement->quantity);
        $this->assertEquals('Test restock', $movement->reason);
        $this->assertEquals(130, (float) InventoryStock::where('inventory_item_id', $this->item->id)->first()->quantity);
    }

    public function test_addition_history_keeps_the_cost_and_location_balance_at_the_time(): void
    {
        $movement = $this->service->addStock($this->item, $this->location, 20, 'adjustment', 'Found stock');
        $this->item->update(['average_cost' => 9.00]);

        $this->assertNull($movement->unit_cost);
        $this->assertEquals(5.00, (float) $movement->fresh()->reference_unit_cost);
        $this->assertEquals(100, (float) $movement->quantity_before);
        $this->assertEquals(120, (float) $movement->quantity_after);
    }

    public function test_deduct_stock_preserves_weighted_average_by_proportional_depletion(): void
    {
        // Fixture already has 100 @ $5 (older). Add a second, newer lot @ $9.
        $this->service->addStock($this->item, $this->location, 50, 'opening', null, 9.00);

        // Selling 120 of 150 leaves 20% of each lot and preserves the weighted average.
        $this->service->deductStock($this->item, $this->location, 120);

        $oldLot = InventoryLot::where('unit_cost', 5.00)->first();
        $newLot = InventoryLot::where('unit_cost', 9.00)->first();
        $this->assertEquals(20, (float) $oldLot->remaining_quantity);
        $this->assertEquals(10, (float) $newLot->remaining_quantity);

        $this->item->refresh();
        $this->assertEqualsWithDelta(6.3333, (float) $this->item->average_cost, 0.0001);
    }

    public function test_adjust_stock_decrease_consumes_lots_and_recomputes_average(): void
    {
        // 100 @ $5 on hand. Physical count finds only 60 — 40 shrank away.
        $this->service->adjustStock($this->item, $this->location, 60, 'Physical count', 'adjustment');

        $lot = InventoryLot::where('product_id', $this->item->id)->first();
        $this->assertEquals(60, (float) $lot->remaining_quantity);

        $this->item->refresh();
        $this->assertEquals(5.0000, (float) $this->item->average_cost);
    }

    public function test_adjust_stock_increase_uses_saved_cost_and_preserves_average(): void
    {
        // A count correction without an explicit cost uses the saved average.
        $this->service->adjustStock($this->item, $this->location, 150, 'Found extra stock', 'adjustment');

        $this->assertEquals(150, (float) InventoryLot::where('product_id', $this->item->id)->sum('remaining_quantity'));

        $this->item->refresh();
        $this->assertEquals(5.0000, (float) $this->item->average_cost);
    }

    public function test_average_cost_holds_at_last_known_value_once_sold_out(): void
    {
        $this->service->deductStock($this->item, $this->location, 100);

        $this->item->refresh();
        $this->assertEquals(0, (float) InventoryStock::where('inventory_item_id', $this->item->id)->first()->quantity);
        // Sold out entirely, but the last real price paid stays as the answer
        // until new stock arrives — not reset to 0.
        $this->assertEquals(5.0000, (float) $this->item->average_cost);
    }
    public function test_blank_cost_on_uncosted_item_is_validation_error_and_no_stock_is_added(): void
    {
        $item = InventoryItem::create(['name' => 'Uncosted product', 'is_active' => true]);
        try {
            $this->service->addStock($item, $this->location, 5);
            $this->fail('Expected cost validation');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('unit_cost', $e->errors());
        }
        $this->assertEquals(0, $item->fresh()->totalQuantity());
        $this->assertEquals(0, InventoryLot::where('product_id', $item->id)->count());
        $this->assertEquals(0, InventoryMovement::where('inventory_item_id', $item->id)->count());
    }
}
