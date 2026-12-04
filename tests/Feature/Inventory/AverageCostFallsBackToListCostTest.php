<?php

namespace Tests\Feature\Inventory;

use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Services\InventoryCostService;
use App\Services\InventoryLotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What an item is worth before anything has been received.
 *
 * average_cost is a weighted average of receipts, so it is genuinely 0.0000
 * until a pallet lands — but an item imported from a cost sheet has a perfectly
 * good list cost sitting right next to it. Showing $0.00 reads as "this stock is
 * worth nothing", not as "nothing has been received yet", and the same zero was
 * being multiplied into snapshot valuations and package values.
 *
 * The average takes over the moment there is one. Until then the list cost is
 * the honest answer.
 */
class AverageCostFallsBackToListCostTest extends TestCase
{
    use RefreshDatabase;

    private function item(array $attributes = []): InventoryItem
    {
        return InventoryItem::create(array_merge([
            'name'      => 'Topps Chrome Hobby Box',
            'sku'       => 'TC-HB',
            'unit_cost' => 89.50,
            'is_active' => true,
        ], $attributes));
    }

    public function test_an_item_with_no_receipts_is_worth_its_list_cost(): void
    {
        $this->assertSame(89.50, $this->item()->effectiveCost());
    }

    public function test_a_received_average_takes_over_from_the_list_cost(): void
    {
        $item = $this->item(['average_cost' => 94.25]);
        $location = InventoryLocation::create(['name' => 'Main Shelf', 'is_active' => true]);
        InventoryStock::create([
            'inventory_item_id' => $item->id,
            'inventory_location_id' => $location->id,
            'quantity' => 4,
        ]);

        $this->assertSame(94.25, $item->effectiveCost());
        $this->assertSame(94.25, $item->suggestedReceiptCost());

        InventoryStock::where('inventory_item_id', $item->id)->update(['quantity' => 0]);
        // Selling out preserves the saved average reference, without
        // carrying the old quantity into the next weighted-average receipt.
        $this->assertSame(94.25, $item->fresh()->effectiveCost());
        $this->assertSame(94.25, $item->fresh()->suggestedReceiptCost());

        // The independent list cost is not overwritten by that reference.
        $this->assertSame(89.50, (float) $item->fresh()->unit_cost);
        app(\App\Services\InventoryService::class)->addStock($item->fresh(), $location, 3, unitCost: 110);
        $this->assertSame(110.0, $item->fresh()->effectiveCost());
        $this->assertSame(3.0, $item->fresh()->totalQuantity());
    }

    public function test_an_item_with_neither_is_worth_nothing_rather_than_erroring(): void
    {
        $item = $this->item(['unit_cost' => 0]);

        $this->assertSame(0.0, $item->effectiveCost());
    }

    public function test_legacy_effective_cost_can_value_unreceived_stock_at_list_cost(): void
    {
        // This was the quiet half: the table showing $0.00 is visible, a
        // snapshot understating the whole warehouse is not.
        $item     = $this->item();
        $location = InventoryLocation::create(['name' => 'Main Shelf', 'is_active' => true]);

        InventoryStock::create([
            'inventory_item_id'     => $item->id,
            'inventory_location_id' => $location->id,
            'quantity'              => 4,
        ]);

        $value = InventoryStock::with('item')->get()
            ->sum(fn ($stock) => $stock->quantity * ($stock->item?->effectiveCost() ?? 0));

        $this->assertSame(358.0, (float) $value);
    }

    public function test_current_inventory_valuation_does_not_fall_back_to_purchase_cost(): void
    {
        $item = $this->item(['average_cost' => 0]);
        $location = InventoryLocation::create(['name' => 'Warehouse', 'is_active' => true]);
        InventoryStock::create([
            'inventory_item_id' => $item->id,
            'inventory_location_id' => $location->id,
            'quantity' => 4,
        ]);

        $service = app(InventoryCostService::class);
        $this->assertSame(89.50, $item->effectiveCost());
        $this->assertSame(0.0, $service->calculateInventoryValue($item));
        $item->forceFill(['average_cost' => 94.25])->save();
        $this->assertSame(377.0, $service->calculateInventoryValue($item));
        $this->assertSame(89.50, (float) $item->fresh()->unit_cost);
    }

    public function test_explicitly_free_stock_does_not_use_purchase_cost(): void
    {
        $item = $this->item(['sale_price' => 140]);
        app(InventoryLotService::class)->open($item, 4, 0);
        $item->refresh();
        $this->assertSame(0.0, $item->effectiveCost());
        $this->assertSame(140.0, $item->marginPotential());
    }

    public function test_the_products_table_and_the_items_table_agree(): void
    {
        // InventoryItem extends Product, so a divergence here would mean two
        // parts of the app valuing the same row differently.
        $product = Product::create([
            'name'      => 'Prizm Blaster',
            'sku'       => 'PZ-BL',
            'unit_cost' => 24.99,
            'is_active' => true,
        ]);

        $this->assertSame(
            $product->effectiveCost(),
            InventoryItem::find($product->id)->effectiveCost(),
        );
    }
}
