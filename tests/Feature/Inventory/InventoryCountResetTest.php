<?php

namespace Tests\Feature\Inventory;

use App\Filament\Resources\InventoryItemResource;
use App\Filament\Resources\InventoryItemResource\Pages\ListInventoryItems;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\User;
use App\Services\InventoryCountReset;
use App\Support\NavVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InventoryCountResetTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private InventoryLocation $a;
    private InventoryLocation $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->enableAdminModules();
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($this->admin);
        $this->a = InventoryLocation::create(['name' => 'Main Warehouse', 'type' => 'main_storage', 'status' => 'active']);
        $profile = \App\Models\Streamer::create(['name' => 'Counting Admin', 'member_type' => 'fulfillment', 'user_id' => $this->admin->id, 'status' => 'active']);
        $this->admin->unsetRelation('streamer');
        $this->b = InventoryLocation::create(['name' => 'Location B', 'streamer_id' => $profile->id, 'status' => 'active']);
        Queue::fake();
    }
    private function item(string $name, float $quantity, bool $active = true): InventoryItem
    {
        $item = InventoryItem::create(['name' => $name, 'unit_cost' => 8, 'average_cost' => 10, 'sale_price' => 20, 'is_active' => $active]);
        InventoryStock::create(['inventory_item_id' => $item->id, 'inventory_location_id' => $this->a->id, 'quantity' => $quantity]);
        return $item;
    }
    public function test_admin_can_reset_all_counts_preserving_catalog_prices_receipts_and_logging_each_change(): void
    {
        $item = $this->item('Box', 5);
        $inactive = $this->item('Inactive box', 2, false);
        $negative = $this->item('Incorrect count', -2);
        InventoryStock::create(['inventory_item_id' => $item->id, 'inventory_location_id' => $this->b->id, 'quantity' => 3]);
        $lot = InventoryLot::create(['product_id' => $item->id, 'quantity' => 12, 'remaining_quantity' => 12, 'unit_cost' => 10, 'status' => 'active', 'received_at' => now()]);
        $result = app(InventoryCountReset::class)->reset($this->admin, 'RESET ALL STOCK', 'Starting a new stock count');
        $this->assertSame(4, $result['rows']);
        $this->assertEquals(0, InventoryStock::sum('quantity'));
        $this->assertDatabaseCount('inventory_movements', 4);
        $this->assertEquals(0, $lot->fresh()->remaining_quantity);
        $this->assertSame('depleted', $lot->fresh()->status);
        $this->assertEquals(12, $lot->fresh()->quantity);
        $this->assertEquals(10, $item->fresh()->average_cost);
        $this->assertEquals(8, $item->fresh()->unit_cost);
        $this->assertEquals(20, $item->fresh()->sale_price);
        $this->assertFalse($inactive->fresh()->is_active);
        $this->assertDatabaseCount('products', 3);
        $this->assertSame($this->admin->id, InventoryMovement::first()->created_by);
        $audit = \Spatie\Activitylog\Models\Activity::where('description', 'All inventory counts reset to zero')->firstOrFail();
        $this->assertCount(4, $audit->properties['stock_before']);
        Queue::assertNothingPushed();
    }
    public function test_selected_mode_only_resets_selected_products_in_all_their_locations(): void
    {
        $selected = $this->item('Selected', 5);
        $other = $this->item('Other', 7);
        InventoryStock::create(['inventory_item_id' => $selected->id, 'inventory_location_id' => $this->b->id, 'quantity' => 2]);
        app(InventoryCountReset::class)->reset($this->admin, 'RESET SELECTED STOCK', 'Recount selected box', [$selected->id]);
        $this->assertEquals(0, $selected->stock()->sum('quantity'));
        $this->assertEquals(7, $other->stock()->sum('quantity'));
        $this->assertDatabaseCount('inventory_movements', 2);
    }
    public function test_canceling_or_failing_confirmation_leaves_stock_unchanged(): void
    {
        $item = $this->item('Keep stock', 5);
        Livewire::test(ListInventoryItems::class)->mountAction('resetAllCounts')->unmountAction();
        Livewire::test(ListInventoryItems::class)->mountAction('resetAllCounts')->setActionData(['confirmation' => 'RESET', 'reason' => 'Count'])->callMountedAction()->assertHasActionErrors(['confirmation']);
        $this->assertEquals(5, $item->stock()->sum('quantity'));
        $this->assertDatabaseCount('inventory_movements', 0);
    }
    public function test_selected_card_action_freezes_selection_when_confirmation_opens(): void
    {
        $selected = $this->item('First', 5);
        $other = $this->item('Second', 7);
        Livewire::test(ListInventoryItems::class)->set('selectedItems', [(string) $selected->id])->mountAction('resetSelectedCounts')
            ->set('selectedItems', [(string) $other->id])->setActionData(['confirmation' => 'RESET SELECTED STOCK', 'reason' => 'Recount first box'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertEquals(0, $selected->stock()->sum('quantity'));
        $this->assertEquals(7, $other->stock()->sum('quantity'));
    }
    public function test_select_all_matching_only_resets_the_matching_products(): void
    {
        $matched = $this->item('Match box', 5);
        $other = $this->item('Other box', 7);
        Livewire::test(ListInventoryItems::class)->set('catalogSearch', 'Match')->call('selectAllMatchingItems')->mountAction('resetSelectedCounts')
            ->setActionData(['confirmation' => 'RESET SELECTED STOCK', 'reason' => 'Recount matching products'])->callMountedAction()->assertHasNoActionErrors();
        $this->assertEquals(0, $matched->stock()->sum('quantity'));
        $this->assertEquals(7, $other->stock()->sum('quantity'));
    }
    public function test_table_selection_has_the_same_reset_behavior(): void
    {
        $matched = $this->item('Selected table row', 5);
        $other = $this->item('Other table row', 7);
        Livewire::test(ListInventoryItems::class)->callTableBulkAction('reset_selected_stock', [$matched], ['confirmation' => 'RESET SELECTED STOCK', 'reason' => 'Recount selected row'])->assertHasNoActionErrors();
        $this->assertEquals(0, $matched->stock()->sum('quantity'));
        $this->assertEquals(7, $other->stock()->sum('quantity'));
    }

    public function test_a_selected_reset_needs_only_a_reason_not_a_typed_phrase(): void
    {
        $card = $this->item('Card box', 5);
        $row = $this->item('Table row', 4);
        $other = $this->item('Untouched', 7);

        Livewire::test(ListInventoryItems::class)->set('selectedItems', [(string) $card->id])->mountAction('resetSelectedCounts')
            ->setActionData(['reason' => 'Clearing it out'])->callMountedAction()->assertHasNoActionErrors();
        Livewire::test(ListInventoryItems::class)->callTableBulkAction('reset_selected_stock', [$row], ['reason' => 'Clearing it out'])->assertHasNoActionErrors();

        $this->assertEquals(0, $card->stock()->sum('quantity'));
        $this->assertEquals(0, $row->stock()->sum('quantity'));
        $this->assertEquals(7, $other->stock()->sum('quantity'));
    }

    public function test_a_selected_reset_only_clears_the_location_being_viewed(): void
    {
        $item = $this->item('Two places', 5); // 5 at Main Warehouse
        InventoryStock::create(['inventory_item_id' => $item->id, 'inventory_location_id' => $this->b->id, 'quantity' => 3]);

        Livewire::test(ListInventoryItems::class)->set('inventoryLocation', (string) $this->a->id)
            ->set('selectedItems', [(string) $item->id])->mountAction('resetSelectedCounts')
            ->setActionData(['reason' => 'Recount the warehouse shelf'])->callMountedAction()->assertHasNoActionErrors();

        $this->assertEquals(0, InventoryStock::where('inventory_item_id', $item->id)->where('inventory_location_id', $this->a->id)->sum('quantity'));
        $this->assertEquals(3, InventoryStock::where('inventory_item_id', $item->id)->where('inventory_location_id', $this->b->id)->sum('quantity'), 'the other location keeps its stock');
    }

    public function test_the_service_scopes_a_selected_reset_to_one_location(): void
    {
        $item = $this->item('Service two places', 4);
        InventoryStock::create(['inventory_item_id' => $item->id, 'inventory_location_id' => $this->b->id, 'quantity' => 6]);

        $result = app(InventoryCountReset::class)->reset($this->admin, 'RESET SELECTED STOCK', 'Location B recount', [$item->id], $this->b->id);

        $this->assertSame(1, $result['rows']);
        $this->assertEquals(4, InventoryStock::where('inventory_location_id', $this->a->id)->where('inventory_item_id', $item->id)->sum('quantity'));
        $this->assertEquals(0, InventoryStock::where('inventory_location_id', $this->b->id)->where('inventory_item_id', $item->id)->sum('quantity'));
    }

    public function test_a_selected_reset_on_all_locations_is_refused(): void
    {
        $item = $this->item('Everywhere', 5);

        Livewire::test(ListInventoryItems::class)->set('inventoryLocation', 'all')
            ->set('selectedItems', [(string) $item->id])->mountAction('resetSelectedCounts');

        $this->assertEquals(5, $item->stock()->sum('quantity'), 'nothing is reset without a single location');
    }

    public function test_whole_location_reset_preserves_other_locations(): void
    {
        $item = $this->item('Two warehouses', 5);
        $other = $this->item('Another product', 7);
        InventoryStock::create(['inventory_item_id' => $item->id, 'inventory_location_id' => $this->b->id, 'quantity' => 3]);
        Livewire::test(ListInventoryItems::class)->set('inventoryLocation', (string) $this->a->id)
            ->mountAction('resetAllCounts')->setActionData(['confirmation' => 'RESET ALL STOCK', 'reason' => 'Warehouse recount'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertEquals(0, InventoryStock::where('inventory_location_id', $this->a->id)->sum('quantity'));
        $this->assertEquals(3, InventoryStock::where('inventory_location_id', $this->b->id)->sum('quantity'));
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_whole_location_reset_refuses_all_locations(): void
    {
        $item = $this->item('Keep stock everywhere', 5);
        Livewire::test(ListInventoryItems::class)->set('inventoryLocation', 'all')->mountAction('resetAllCounts');
        $this->assertEquals(5, $item->stock()->sum('quantity'));
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_empty_selection_cannot_fall_back_to_resetting_all_stock(): void
    {
        $item = $this->item('Must remain', 5);
        try { app(InventoryCountReset::class)->reset($this->admin, 'RESET SELECTED STOCK', 'Empty selection', []); $this->fail('Empty selection accepted'); }
        catch (ValidationException) { $this->assertEquals(5, $item->stock()->sum('quantity')); }
    }
    public function test_streamers_and_read_only_admins_cannot_reset_counts(): void
    {
        $this->item('Must remain', 5);
        $streamer = User::factory()->create();
        $streamer->assignRole(Role::findOrCreate('streamer', 'web'));
        $this->assertFalse(InventoryCountReset::canReset($streamer));
        NavVisibility::setReadOnlyForRole('admin', [InventoryItemResource::class]);
        $this->assertFalse(InventoryCountReset::canReset($this->admin));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(InventoryCountReset::class)->reset($this->admin, 'RESET ALL STOCK', 'Not allowed');
    }
    public function test_reset_failure_rolls_back_stock_and_movements_together(): void
    {
        $item = $this->item('Must remain', 5);
        $this->mock(\App\Services\InventoryLotService::class, fn ($mock) => $mock->shouldReceive('consume')->andThrow(new \RuntimeException('Test failure')));
        try { app(InventoryCountReset::class)->reset($this->admin, 'RESET ALL STOCK', 'Test rollback'); $this->fail('Expected failure'); }
        catch (\RuntimeException $e) { $this->assertSame('Test failure', $e->getMessage()); }
        $this->assertEquals(5, $item->stock()->sum('quantity'));
        $this->assertDatabaseCount('inventory_movements', 0);
    }
}
