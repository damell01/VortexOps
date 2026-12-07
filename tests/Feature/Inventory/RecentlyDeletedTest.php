<?php

namespace Tests\Feature\Inventory;

use App\Filament\Pages\RecentlyDeleted;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\User;
use App\Services\InventoryCountReset;
use App\Services\InventoryItemDeleter;
use App\Services\InventoryRecentlyDeleted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RecentlyDeletedTest extends TestCase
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
        $this->b = InventoryLocation::create(['name' => 'Shelf B', 'status' => 'active']);
        Queue::fake();
    }

    private function item(string $name, array $stock): InventoryItem
    {
        $item = InventoryItem::create(['name' => $name, 'unit_cost' => 8, 'average_cost' => 10, 'sale_price' => 20, 'is_active' => true]);
        foreach ($stock as $locationId => $quantity) {
            InventoryStock::create(['inventory_item_id' => $item->id, 'inventory_location_id' => $locationId, 'quantity' => $quantity]);
        }
        return $item;
    }

    private function service(): InventoryRecentlyDeleted
    {
        return app(InventoryRecentlyDeleted::class);
    }

    private function onHand(InventoryItem $item, InventoryLocation $location): float
    {
        return (float) InventoryStock::where('inventory_item_id', $item->id)->where('inventory_location_id', $location->id)->sum('quantity');
    }

    public function test_a_deleted_item_comes_back_with_its_stock_where_it_was(): void
    {
        $item = $this->item('Hobby box', [$this->a->id => 5, $this->b->id => 2]);
        app(InventoryItemDeleter::class)->delete($item, true, 'Cleaning up');
        $this->assertSoftDeleted($item);

        $listed = $this->service()->deletedItems(now()->subDays(7))->firstWhere('id', $item->id);
        $this->assertNotNull($listed);
        $this->assertEquals(7, $listed['units']);

        $result = $this->service()->restoreItems([$item->id], true);

        $this->assertSame(1, $result['restored']);
        $this->assertNotSoftDeleted($item);
        $this->assertEquals(5, $this->onHand($item, $this->a));
        $this->assertEquals(2, $this->onHand($item, $this->b));
    }

    public function test_restore_only_leaves_stock_at_zero(): void
    {
        $item = $this->item('Blaster', [$this->a->id => 4]);
        app(InventoryItemDeleter::class)->delete($item, true);

        $this->service()->restoreItems([$item->id], false);

        $this->assertNotSoftDeleted($item);
        $this->assertEquals(0, $this->onHand($item, $this->a));
    }

    public function test_an_older_untagged_deletion_is_found_by_its_reason(): void
    {
        // Deletions before write-offs were tagged carried only this reason text.
        $item = $this->item('Old delete', [$this->a->id => 0]);
        $item->delete();
        $deletedAt = $item->fresh()->deleted_at;
        InventoryMovement::withoutGlobalScopes()->create([
            'inventory_item_id' => $item->id, 'from_location_id' => $this->a->id, 'quantity' => 3,
            'quantity_before' => 3, 'quantity_after' => 0, 'reference_unit_cost' => 10, 'movement_type' => 'adjustment',
            'reason' => InventoryRecentlyDeleted::LEGACY_DELETE_REASON.': old cleanup',
        ])->forceFill(['created_at' => $deletedAt->copy()->subSeconds(2)])->saveQuietly();

        $this->service()->restoreItems([$item->id], true);

        $this->assertEquals(3, $this->onHand($item, $this->a));
    }

    public function test_restoring_twice_does_not_double_the_stock(): void
    {
        $item = $this->item('Once only', [$this->a->id => 6]);
        app(InventoryItemDeleter::class)->delete($item, true);

        $this->service()->restoreItems([$item->id], true);
        $again = $this->service()->restoreItems([$item->id], true);

        $this->assertSame(0, $again['restored']);
        $this->assertEquals(6, $this->onHand($item, $this->a));
    }

    public function test_a_stock_reset_can_be_undone_once(): void
    {
        $item = $this->item('Reset me', [$this->a->id => 5, $this->b->id => 3]);
        app(InventoryCountReset::class)->reset($this->admin, InventoryCountReset::SELECTED_CONFIRMATION, 'Recount', [$item->id], $this->a->id);
        $this->assertEquals(0, $this->onHand($item, $this->a));

        $reset = $this->service()->resets(now()->subDays(7))->first();
        $this->assertNotNull($reset);
        $this->assertTrue($reset['undoable']);
        $this->assertFalse($reset['undone']);

        $this->service()->undoReset($this->admin, $reset['id']);
        $this->assertEquals(5, $this->onHand($item, $this->a));
        $this->assertEquals(3, $this->onHand($item, $this->b), 'the other location was never touched');
        $this->assertTrue($this->service()->resets(now()->subDays(7))->first()['undone']);

        $this->expectException(ValidationException::class);
        $this->service()->undoReset($this->admin, $reset['id']);
    }

    public function test_undo_adds_to_a_count_that_changed_since(): void
    {
        $item = $this->item('Moved on', [$this->a->id => 5]);
        app(InventoryCountReset::class)->reset($this->admin, InventoryCountReset::SELECTED_CONFIRMATION, 'Recount', [$item->id], $this->a->id);
        InventoryStock::where('inventory_item_id', $item->id)->where('inventory_location_id', $this->a->id)->update(['quantity' => 2]);

        $this->service()->undoReset($this->admin, $this->service()->resets(now()->subDays(7))->first()['id']);

        $this->assertEquals(7, $this->onHand($item, $this->a));
    }

    public function test_undo_from_a_day_on_rewinds_that_day_and_later_only(): void
    {
        $early = $this->item('Early reset', [$this->a->id => 4]);
        $late = $this->item('Late reset', [$this->a->id => 9]);

        app(InventoryCountReset::class)->reset($this->admin, InventoryCountReset::SELECTED_CONFIRMATION, 'Old recount', [$early->id], $this->a->id);
        // Move the first reset three days back.
        InventoryMovement::withoutGlobalScopes()->where('reference_type', InventoryRecentlyDeleted::RESET_REFERENCE)
            ->update(['created_at' => now()->subDays(3)]);
        app(InventoryCountReset::class)->reset($this->admin, InventoryCountReset::SELECTED_CONFIRMATION, 'Bad recount', [$late->id], $this->a->id);

        $today = \App\Support\BusinessTime::local(now())->toDateString();
        $result = $this->service()->undoResetsFrom($this->admin, $today);

        $this->assertSame(1, $result['resets']);
        $this->assertEquals(9, $this->onHand($late, $this->a));
        $this->assertEquals(0, $this->onHand($early, $this->a), 'a reset before that day stays in place');

        $threeDaysAgo = \App\Support\BusinessTime::local(now()->subDays(3))->toDateString();
        $again = $this->service()->undoResetsFrom($this->admin, $threeDaysAgo);

        $this->assertSame(1, $again['resets'], 'only the reset not already undone');
        $this->assertEquals(4, $this->onHand($early, $this->a));
        $this->assertEquals(9, $this->onHand($late, $this->a), 'nothing is put back twice');
    }

    public function test_the_page_lists_and_restores_for_an_admin(): void
    {
        $item = $this->item('Page item', [$this->a->id => 1]);
        app(InventoryItemDeleter::class)->delete($item, true);

        Livewire::test(RecentlyDeleted::class)
            ->assertOk()
            ->assertSee('Page item')
            ->call('restore', $item->id, true);

        $this->assertNotSoftDeleted($item);
        $this->assertEquals(1, $this->onHand($item, $this->a));
    }

    public function test_someone_without_inventory_admin_rights_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->create());

        $this->assertFalse(RecentlyDeleted::canAccess());
    }
}
