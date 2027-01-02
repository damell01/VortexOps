<?php

namespace Tests\Feature\Inventory;

use App\Filament\Resources\InventoryItemResource\Pages\InventoryAllocations;
use App\Filament\Resources\InventoryItemResource\Pages\ViewInventoryItem;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InventoryAllocationsTest extends TestCase
{
    use RefreshDatabase;

    private InventoryItem $item;
    private InventoryLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAdminModules();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
        $this->item = InventoryItem::create(['name' => 'Chrome Box', 'sku' => 'CHR-1', 'is_active' => true]);
        $this->location = InventoryLocation::create(['name' => 'Main', 'type' => 'main_storage', 'status' => 'active']);
        app(InventoryService::class)->addStock($this->item, $this->location, 12, unitCost: 25);
    }

    public function test_item_action_removes_stock_and_preserves_yearly_cost(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(12, 0));
        Livewire::test(ViewInventoryItem::class, ['record' => $this->item])
            ->callAction('allocateStock', ['location_id' => $this->location->id, 'category' => 'inventory_promotion',
                'quantity' => 10, 'comment' => 'Holiday campaign'])->assertHasNoActionErrors();
        $this->assertEquals(2, $this->item->stock()->sole()->quantity);
        $this->assertDatabaseHas('inventory_movements', ['reference_type' => 'inventory_promotion',
            'quantity_before' => 12, 'quantity_after' => 2, 'created_by' => auth()->id()]);
        $this->travelTo(now()->addDay());
        $service = app(InventoryService::class);
        $service->addStock($this->item, $this->location, 2, unitCost: 75);
        $service->allocateStock($this->item, $this->location, ['category'=>'inventory_donation','quantity'=>1,'comment'=>'Library']);
        Livewire::test(InventoryAllocations::class)->assertSee('Library')->assertDontSee('Holiday campaign')
            ->set('year', 2026)->assertSee('Holiday campaign')->assertSee('$250.00')->assertDontSee('Library')
            ->set('category', 'inventory_donation')->assertDontSee('Holiday campaign');
    }

    public function test_missing_cost_is_disclosed_and_ordinary_adjustments_are_excluded(): void
    {
        $unknown = InventoryItem::create(['name' => 'Unpriced box', 'sku' => 'U-1', 'is_active' => true]);
        \App\Models\InventoryStock::create(['inventory_item_id' => $unknown->id,
            'inventory_location_id' => $this->location->id, 'quantity' => 3]);
        $service = app(InventoryService::class);
        $service->adjustStockBy($this->item, $this->location, -1, 'Ordinary count');
        $service->allocateStock($unknown, $this->location, ['category'=>'inventory_donation','quantity'=>1]);
        Livewire::test(InventoryAllocations::class)->assertSee('1 missing cost')
            ->assertSee('Unpriced box')->assertDontSee('Ordinary count');
    }

    public function test_overdraw_is_rejected_without_changing_stock(): void
    {
        try {
            app(InventoryService::class)->allocateStock($this->item, $this->location, ['category'=>'inventory_donation','quantity'=>13]);
            $this->fail('Overdraw was accepted');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }
        $this->assertEquals(12, $this->item->stock()->sole()->quantity);
        $this->assertDatabaseMissing('inventory_movements', ['reference_type'=>'inventory_donation']);
    }

    public static function allocationRoles(): array
    {
        return [
            'admin' => [['admin']],
            'super admin' => [['super_admin']],
            'fulfillment admin' => [['fulfillment_admin']],
            'streamer admin' => [['streamer', User::SHOW_SUPERVISOR_ROLE]],
            'supervisor' => [[User::SHOW_SUPERVISOR_ROLE]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('allocationRoles')]
    public function test_operational_admins_can_allocate_and_review_stock(array $roles): void
    {
        $user = User::factory()->create();
        foreach ($roles as $role) $user->assignRole(Role::findOrCreate($role, 'web'));
        $this->actingAs($user);
        if ($user->isFulfillmentAdmin()) {
            $this->assertFalse(\App\Support\StockGate::canChange($user, $this->location));
            Livewire::test(\App\Filament\Resources\InventoryItemResource\Pages\ListInventoryItems::class)
                ->assertSee('View item &amp; allocate', false);
        }
        Livewire::test(ViewInventoryItem::class, ['record' => $this->item])
            ->assertSee('Promotions &amp; Donations', false)
            ->callAction('allocateStock', ['location_id' => $this->location->id, 'quantity' => 1,
                'category' => 'inventory_donation', 'comment' => 'School fundraiser'])
            ->assertHasNoActionErrors();
        Livewire::test(InventoryAllocations::class)->assertSee('School fundraiser');
        $this->assertEquals(11, $this->item->stock()->sole()->quantity);
    }

    public function test_non_admin_cannot_access_the_report_or_remove_stock(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(InventoryAllocations::class)->assertForbidden();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(InventoryService::class)->allocateStock($this->item, $this->location, ['category'=>'inventory_donation','quantity'=>1]);
    }
}
