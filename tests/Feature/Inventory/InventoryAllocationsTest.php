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

    private \App\Models\Business $business;
    private InventoryItem $item;
    private InventoryLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAdminModules();
        $this->business = \App\Models\Business::create(['name'=>'Test business']);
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
            ->callAction('allocateStock', ['location_id' => $this->location->id, 'business_id'=>$this->business->id, 'category' => 'inventory_promotion',
                'quantity' => 10, 'comment' => 'Holiday campaign'])->assertHasNoActionErrors();
        $this->assertEquals(2, $this->item->stock()->sole()->quantity);
        $this->assertDatabaseHas('inventory_movements', ['reference_type' => 'inventory_promotion',
            'quantity_before' => 12, 'quantity_after' => 2, 'created_by' => auth()->id()]);
        $this->travelTo(now()->addDay());
        $service = app(InventoryService::class);
        $service->addStock($this->item, $this->location, 2, unitCost: 75);
        $service->allocateStock($this->item, $this->location, ['business_id'=>$this->business->id,'category'=>'inventory_donation','quantity'=>1,'comment'=>'Library']);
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
        $service->allocateStock($unknown, $this->location, ['business_id'=>$this->business->id,'category'=>'inventory_donation','quantity'=>1]);
        $today = \App\Support\BusinessTime::local()->toDateString();
        $rows = \App\Services\AccountingAllocations::rows($this->business->id, $today, $today);
        $this->assertCount(1, $rows);
        $this->assertNull(\App\Services\AccountingAllocations::totals($rows)['inventory_donation']);
        Livewire::test(InventoryAllocations::class)->assertSee('1 missing cost')
            ->assertSee('Unpriced box')->assertDontSee('Ordinary count');
    }

    public function test_button_explains_empty_stock_and_accepts_fractional_stock(): void
    {
        $service = app(InventoryService::class);
        $service->adjustStockBy($this->item, $this->location, -12, 'Empty shelf');
        Livewire::test(ViewInventoryItem::class, ['record' => $this->item])
            ->assertSee('Promotions &amp; Donations', false)
            ->assertSee('No stock available at locations you can use.');
        $service->addStock($this->item, $this->location, 0.5, unitCost: 25);
        Livewire::test(ViewInventoryItem::class, ['record' => $this->item])
            ->assertSee('Record a giveaway or donation from this item.')
            ->callAction('allocateStock', ['location_id'=>$this->location->id, 'business_id'=>$this->business->id,
                'category'=>'inventory_promotion', 'quantity'=>0.5])->assertHasNoActionErrors()
            ->assertSee('No stock available at locations you can use.');
    }

    public function test_overdraw_is_rejected_without_changing_stock(): void
    {
        try {
            app(InventoryService::class)->allocateStock($this->item, $this->location, ['business_id'=>$this->business->id,'category'=>'inventory_donation','quantity'=>13]);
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
                'business_id'=>$this->business->id, 'category' => 'inventory_donation', 'comment' => 'School fundraiser'])
            ->assertHasNoActionErrors();
        Livewire::test(InventoryAllocations::class)->assertSee('School fundraiser');
        $this->assertEquals(11, $this->item->stock()->sole()->quantity);
    }

    public function test_non_admin_cannot_access_the_report_or_remove_stock(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(InventoryAllocations::class)->assertForbidden();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(InventoryService::class)->allocateStock($this->item, $this->location, ['business_id'=>$this->business->id,'category'=>'inventory_donation','quantity'=>1]);
    }

    public function test_accountant_sees_removals_once_in_profit_and_separately_from_sales(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 12)->setTime(12, 0));
        $scope = ['business'=>$this->business->id, 'from'=>'2026-11-01', 'until'=>'2026-11-30'];
        $url = fn ($sheet) => route('accounting.workbook', ['sheet'=>$sheet] + $scope);
        $sales = $this->getJson($url('sales'))->assertOk()->json('rows');
        foreach (['inventory_promotion'=>10, 'inventory_donation'=>1] as $category=>$quantity) {
            app(InventoryService::class)->allocateStock($this->item, $this->location, [
                'business_id'=>$this->business->id, 'category'=>$category, 'quantity'=>$quantity, 'comment'=>'Holiday campaign',
            ]);
        }
        \Illuminate\Support\Facades\DB::table('accounting_monthly_expenses')->insert([
            'business_id'=>$this->business->id,'month'=>'2026-11-01','covered_salaries'=>0,'covered_expenses'=>0,
            'other_salaries'=>0,'other_expenses'=>0,'notes'=>'Fixture','updated_by'=>auth()->id(),
        ]);
        $profit = app(\App\Services\AccountingBusinessProfit::class)->monthly($this->business->id, $scope['from'], $scope['until'],
            collect([(object)['month'=>'2026-11 subtotal','business'=>1000,'burden'=>0]]));
        $this->assertEquals(725, $profit->first()->profit);
        $this->assertEquals(725, $profit->last()->profit);
        $accountant = User::factory()->create();
        $accountant->assignRole(Role::findOrCreate(User::ACCOUNTING_ROLE, 'web'));
        $this->actingAs($accountant);
        $this->assertFalse(InventoryService::canAllocate());
        $this->getJson($url('expenses'))->assertUnprocessable();
        $accountant->accountingBusinesses()->attach($this->business);
        $this->getJson($url('sales'))->assertOk()->assertJsonPath('rows',$sales)->assertJsonPath('allocations.inventory_promotion',250);
        $this->getJson($url('expenses'))->assertOk()->assertJsonPath('rows.0.inventory_donation',25)->assertSee('Holiday campaign');
        $file = tempnam(sys_get_temp_dir(), 'allocations');
        try {
            file_put_contents($file, $this->get($url('xlsx'))->assertOk()->streamedContent());
            $sheet = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($file)->getSheetByName('Promotions & Donations');
            $this->assertSame('Chrome Box', $sheet->getCell('C3')->getValue());
            $this->assertEquals(250, $sheet->getCell('G3')->getValue());
            $this->assertSame('Holiday campaign', $sheet->getCell('H3')->getValue());
        } finally {
            unlink($file);
        }
    }
}
