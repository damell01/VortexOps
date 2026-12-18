<?php

namespace Tests\Feature\Inventory;

use App\Filament\Pages\InventoryOverview;
use App\Filament\Resources\InventoryItemResource;
use App\Filament\Resources\InventoryItemResource\Pages\ListInventoryItems;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryStock;
use App\Models\Streamer;
use App\Models\User;
use App\Support\InventoryExportAccess;
use App\Support\InventoryVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The whole-catalog CSV and the inventory report PDF are admin-only (they
 * carry costs). The buttons that open them must hide for anyone the download
 * would refuse, instead of leading them to "access denied".
 */
class InventoryExportButtonsTest extends TestCase
{
    use RefreshDatabase;

    private InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAdminModules();
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('streamer', 'web');
        $main = InventoryLocation::create(['name' => 'Main Warehouse', 'type' => 'main_storage', 'status' => 'active']);
        $this->item = InventoryItem::create(['name' => 'Export Box', 'sku' => 'EXPORT-BOX', 'average_cost' => 12.5, 'is_active' => true]);
        InventoryStock::create(['inventory_item_id' => $this->item->id, 'inventory_location_id' => $main->id, 'quantity' => 4]);
    }

    private function streamerWithInventoryAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('streamer');
        $profile = Streamer::updateOrCreate(['user_id' => $user->id], ['name' => 'Shelf Streamer', 'user_id' => $user->id, 'status' => 'active']);
        $shelf = InventoryLocation::create(['name' => 'Streamer Shelf', 'type' => 'streamer_inventory', 'streamer_id' => $profile->id, 'status' => 'active']);
        InventoryStock::create(['inventory_item_id' => $this->item->id, 'inventory_location_id' => $shelf->id, 'quantity' => 1]);
        InventoryVisibility::flushMemo();
        $this->actingAs($user->fresh());

        return $user->fresh();
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');
        InventoryVisibility::flushMemo();
        $this->actingAs($user);

        return $user;
    }

    public function test_non_admin_with_inventory_access_sees_no_export_buttons_and_is_still_refused(): void
    {
        $user = $this->streamerWithInventoryAccess();
        $this->assertTrue(InventoryItemResource::canAccess(), 'The streamer must be able to open inventory for this test to mean anything.');
        $this->assertFalse(InventoryExportAccess::canExport($user));

        $list = Livewire::test(ListInventoryItems::class)->assertOk()->html();
        $this->assertStringNotContainsString(route('export.inventory-pdf'), $list);
        $this->assertStringNotContainsString(route('export.inventory-items'), $list);
        $this->assertStringNotContainsString('Report PDF', $list);
        $this->assertStringNotContainsString('Export CSV', $list);

        $overview = Livewire::test(InventoryOverview::class)->call('setTab', 'reports')->assertOk()->html();
        $this->assertStringNotContainsString(route('export.inventory-items'), $overview);
        $this->assertStringNotContainsString('Export CSV', $overview);

        $this->get(route('export.inventory-items'))->assertForbidden();
        $this->get(route('export.inventory-pdf').'?download=1')->assertForbidden();
    }

    public function test_admin_sees_the_export_buttons_and_gets_the_files(): void
    {
        $user = $this->admin();
        $this->assertTrue(InventoryExportAccess::canExport($user));

        $list = Livewire::test(ListInventoryItems::class)->assertOk();
        $html = $list->html();
        $this->assertStringContainsString(route('export.inventory-pdf'), $html);
        $this->assertStringContainsString(route('export.inventory-items'), $html);
        $this->assertStringContainsString('Report PDF', $html);
        $this->assertStringContainsString('Export CSV', $html);
        $this->assertStringNotContainsString('Export Excel', $html);

        $overview = Livewire::test(InventoryOverview::class)->call('setTab', 'reports')->assertOk()->html();
        $this->assertStringContainsString(route('export.inventory-items'), $overview);
        $this->assertStringContainsString('Export CSV', $overview);

        $csv = $this->get(route('export.inventory-items'));
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('.csv', (string) $csv->headers->get('Content-Disposition'));
        $this->assertStringContainsString('EXPORT-BOX', $csv->streamedContent());

        $pdf = $this->get(route('export.inventory-pdf').'?download=1');
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }
}
