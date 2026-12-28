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
    public function test_standard_admin_can_adjust_cost_but_cannot_revalue_hidden_stock(): void
    {
        $this->enableAdminModules();
        $admin = User::factory()->create();
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
        $item = InventoryItem::create(['name' => 'Admin cost correction', 'is_active' => true]);
        $location = InventoryLocation::create(['name' => 'Main Warehouse', 'type' => 'main_storage', 'status' => 'active']);
        app(InventoryService::class)->addStock($item, $location, 10, 'opening', 'Receipt', 20);
        \App\Support\InventoryVisibility::flushMemo();
        $this->assertTrue(InventoryAverageCostAdjustment::canAdjust($item));
        $service = app(InventoryAverageCostAdjustment::class);
        $this->assertEquals(10, $service->preview($item)['quantity']);
        $service->adjust($item, 15, 'Verified cost', 20, 10);
        $this->assertEquals(15, $item->fresh()->costBasis());

        \App\Models\Setting::set('inventory_hidden_admins:'.$location->id, json_encode([$admin->id]));
        \App\Support\InventoryVisibility::flushMemo();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->adjust($item, 12, 'Restricted stock', 15, 10);
    }

    public function test_admin_can_correct_catalog_target_without_revaluing_restricted_stock(): void
    {
        $this->enableAdminModules();
        $owner = User::factory()->create(['email' => config('app.owner_email')]);
        $admin = User::factory()->create();
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        $this->actingAs($owner);
        $item = InventoryItem::create(['name' => 'Imported SKU pricing', 'sku' => 'PRICE-CORRECTION', 'sale_price' => 30, 'is_active' => true]);
        $main = InventoryLocation::create(['name' => 'Main Warehouse', 'type' => 'main_storage', 'status' => 'active']);
        $hidden = InventoryLocation::create(['name' => 'Restricted Warehouse', 'type' => 'other', 'status' => 'active']);
        app(InventoryService::class)->addStock($item, $main, 10, 'opening', 'Receipt one', 20);
        app(InventoryService::class)->addStock($item->fresh(), $hidden, 5, 'opening', 'Receipt two', 25);
        $average = $item->fresh()->average_cost;
        $reference = $item->fresh()->unit_cost;
        $lots = InventoryLot::where('product_id', $item->id)->orderBy('id')->get()->toArray();
        $moves = InventoryMovement::where('inventory_item_id', $item->id)->orderBy('id')->get()->toArray();

        \App\Models\Setting::set('inventory_hidden_admins:'.$hidden->id, json_encode([$admin->id]));
        $this->actingAs($admin);
        \App\Support\InventoryVisibility::flushMemo();
        $this->assertTrue(InventoryAverageCostAdjustment::canAdjust($item));
        $this->assertFalse(InventoryAverageCostAdjustment::canAdjustVisibleStock($item));
        \Livewire\Livewire::test(\App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem::class, ['record' => $item->id])
            ->assertActionHidden('adjust_average_cost')
            ->fillForm(['sale_price' => 39])
            ->call('save')->assertHasNoFormErrors();
        $this->assertEquals(39, $item->fresh()->sale_price);
        $sheet = \Livewire\Livewire::test(\App\Filament\Resources\InventoryItemResource\Pages\InventorySpreadsheet::class);
        $index = collect($sheet->get('rows'))->search(fn ($row) => (int) $row['id'] === $item->id);
        $this->assertNotFalse($index);
        $sheet->assertSet('rows.'.$index.'.cost_allowed', false)
            ->set('rows.'.$index.'.sale_price', '42.50')
            ->call('saveRows')->assertHasNoErrors();
        $this->assertEquals(42.50, $item->fresh()->sale_price);
        $this->assertEquals($average, $item->fresh()->average_cost);
        $this->assertEquals($reference, $item->fresh()->unit_cost);

        $this->actingAs($owner);
        \App\Support\InventoryVisibility::flushMemo();
        $this->assertSame($lots, InventoryLot::where('product_id', $item->id)->orderBy('id')->get()->toArray());
        $this->assertSame($moves, InventoryMovement::where('inventory_item_id', $item->id)->orderBy('id')->get()->toArray());
        $this->assertEquals(15, $item->fresh()->totalQuantity());
    }

    public function test_real_admin_can_blind_correct_average_on_restricted_stock_without_exposing_it(): void
    {
        $this->enableAdminModules();
        $owner = User::factory()->create(['email' => config('app.owner_email')]);
        $admin = User::factory()->create();
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        $other = User::factory()->create();
        $other->assignRole('admin');
        $supervisor = User::factory()->create();
        $supervisor->assignRole(\Spatie\Permission\Models\Role::findOrCreate('streamer_supervisor', 'web'));
        $this->actingAs($owner);
        $item = InventoryItem::create(['name' => 'Restricted cost test', 'sku' => 'BLIND-COST', 'sale_price' => 40, 'is_active' => true]);
        $main = InventoryLocation::create(['name' => 'Main Warehouse', 'type' => 'main_storage', 'status' => 'active']);
        $hidden = InventoryLocation::create(['name' => 'Private Shelf', 'type' => 'streamer_inventory', 'status' => 'active']);
        app(InventoryService::class)->addStock($item, $main, 10, 'opening', 'Receipt one', 20);
        app(InventoryService::class)->addStock($item->fresh(), $hidden, 5, 'opening', 'Receipt two', 25);
        $moves = InventoryMovement::where('inventory_item_id', $item->id)->orderBy('id')->get()->toArray();
        \App\Models\Setting::set('inventory_hidden_admins:'.$hidden->id, json_encode([$admin->id, $other->id]));

        $service = app(InventoryAverageCostAdjustment::class);
        $this->actingAs($admin);
        \App\Support\InventoryVisibility::flushMemo();
        $this->assertFalse(InventoryAverageCostAdjustment::canAdjustVisibleStock($item));
        $this->assertTrue(InventoryAverageCostAdjustment::canAdjustRestrictedStock($item));
        $this->assertFalse(in_array($hidden->id, \App\Support\InventoryVisibility::locationIdsFor($admin), true));
        $token = $service->restrictedPreviewToken($item);

        $this->actingAs($other);
        \App\Support\InventoryVisibility::flushMemo();
        try {
            $service->adjustRestricted($item, 14, 'Wrong actor', $token);
            $this->fail('Another user must not reuse a correction token.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('invalid or expired', $e->getMessage());
        }

        $this->actingAs($supervisor);
        \App\Support\InventoryVisibility::flushMemo();
        $this->assertFalse(InventoryAverageCostAdjustment::canAdjustRestrictedStock($item));
        try {
            $service->adjustRestricted($item, 14, 'Supervisor cannot use blind correction', $token);
            $this->fail('Restricted supervisor should be denied.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->actingAs($owner);
        \App\Support\InventoryVisibility::flushMemo();
        app(InventoryService::class)->addStock($item->fresh(), $main, 1, 'opening', 'New receipt', 30);
        $moves = InventoryMovement::where('inventory_item_id', $item->id)->orderBy('id')->get()->toArray();
        $this->actingAs($admin);
        \App\Support\InventoryVisibility::flushMemo();
        try {
            $service->adjustRestricted($item, 14, 'Stale preview', $token);
            $this->fail('A new receipt must invalidate the token.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('changed since', $e->getMessage());
        }

        $page = \Livewire\Livewire::test(\App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem::class, ['record' => $item->id])
            ->assertActionVisible('adjust_restricted_average_cost')
            ->assertActionHidden('adjust_average_cost')
            ->mountAction('adjust_restricted_average_cost');
        $actionData = $page->get('mountedActions.0.data');
        $this->assertIsString($actionData['snapshot_token']);
        $this->assertNotEmpty($actionData['snapshot_token']);
        $this->assertEmpty(array_diff(array_keys($actionData), ['snapshot_token', 'new_cost', 'reason']));
        $page->set('mountedActions.0.data.new_cost', 17)
            ->set('mountedActions.0.data.reason', 'SKU import correction')
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertEquals(17, $item->fresh()->average_cost);
        $this->assertEquals(40, $item->fresh()->sale_price);
        $this->assertFalse(in_array($hidden->id, \App\Support\InventoryVisibility::locationIdsFor($admin), true));

        $activity = \Spatie\Activitylog\Models\Activity::where('subject_id', $item->id)
            ->where('event', 'average_cost_adjusted')->latest('id')->firstOrFail();
        $this->assertEqualsCanonicalizing(['previous_cost', 'new_cost', 'reason', 'restricted_stock_correction'], array_keys($activity->properties->all()));
        $this->actingAs($owner);
        \App\Support\InventoryVisibility::flushMemo();
        $this->assertSame($moves, InventoryMovement::where('inventory_item_id', $item->id)->orderBy('id')->get()->toArray());
        $this->assertEquals(16, $item->fresh()->totalQuantity());
        $this->assertEquals(3, InventoryLot::where('product_id', $item->id)->count());
        $this->assertEquals(17, InventoryLot::where('product_id', $item->id)->where('status', InventoryLot::STATUS_ACTIVE)->min('unit_cost'));
    }

    public function test_fulfillment_only_role_cannot_adjust_average_cost(): void
    {
        $user = User::factory()->create();
        $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('fulfillment_admin', 'web'));
        $this->actingAs($user);
        $item = InventoryItem::create(['name' => 'Restricted correction', 'is_active' => true]);
        $this->assertFalse(InventoryAverageCostAdjustment::canAdjust($item));
    }

    public function test_sold_out_cost_and_target_can_be_saved_without_quantity_or_reason(): void
    {
        $this->enableAdminModules();
        $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));
        $item = InventoryItem::create(['name' => 'Sold out pricing', 'average_cost' => 20, 'sale_price' => 30, 'is_active' => true]);
        $service = app(InventoryAverageCostAdjustment::class);
        $service->adjust($item, 25, '', 20, 0);
        app(\App\Services\InventoryLotService::class)->recompute($item->fresh());
        $this->assertEquals(25, $item->fresh()->average_cost);
        \Livewire\Livewire::test(\App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem::class, ['record' => $item->id])
            ->fillForm(['average_cost' => 27, 'sale_price' => 39])
            ->call('save')->assertHasNoFormErrors();
        $this->assertEquals(27, $item->fresh()->average_cost);
        $this->assertEquals(39, $item->fresh()->sale_price);
        $this->assertEquals(0, $item->fresh()->totalQuantity());
        $this->assertEquals(0, InventoryLot::where('product_id', $item->id)->count());
    }
}
