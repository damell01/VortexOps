<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\DashboardImproved;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fulfillment people who land on the dashboard (rather than Fulfillment
 * Home) used to get the header and stat tiles twice: a violet hero at the
 * top and a second hero with the same tiles further down. There is one now,
 * carrying every figure the two showed between them.
 */
class FulfillmentDashboardHeaderOnceTest extends TestCase
{
    use RefreshDatabase;

    private const TILES = ['Shows to work', 'Active stations', 'Buyers waiting', 'Open shipments', 'Open issues', 'Delivered today'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAdminModules();
        foreach (['fulfillment', 'fulfillment_admin', 'admin'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    /**
     * Fulfillment people normally land on Fulfillment Home. With it closed
     * (fulfillment rides along with Streams, so both modules off) they stay
     * on the dashboard, which is where the doubled header showed.
     */
    private function withoutFulfillmentHome(): void
    {
        $this->enableAdminModules(array_values(array_diff(array_keys(\App\Support\AdminModules::definitions()), ['fulfillment', 'streams'])));
        $this->assertFalse(\App\Support\AdminModules::isEnabled('fulfillment'));
    }

    private function countIn(string $html, string $needle): int
    {
        return substr_count(mb_strtolower($html), mb_strtolower($needle));
    }

    public function test_packer_sees_one_header_and_each_tile_once(): void
    {
        // A packer whose profile is inactive is not a Fulfillment Home
        // member, so they stay on the dashboard with the module on.
        $packer = User::factory()->create();
        $packer->assignRole('fulfillment');
        $packer->streamer()->update(['status' => 'inactive']);
        $this->actingAs($packer->fresh());
        $this->assertFalse(\App\Filament\Pages\FulfillmentHome::canAccess());

        $html = Livewire::test(DashboardImproved::class)->assertOk()->assertNoRedirect()->html();

        $this->assertSame(1, $this->countIn($html, 'data-vx-workspace="fulfillment"'));
        $this->assertSame(1, $this->countIn($html, '>Fulfillment Operations<'), 'One fulfillment header, not two.');
        $this->assertSame(0, $this->countIn($html, 'Vortex Ops / Fulfillment Center'));
        $this->assertSame(1, $this->countIn($html, 'My Packing Workspace'));
        $this->assertSame(0, $this->countIn($html, 'Shipping work that needs attention'));
        foreach (self::TILES as $label) {
            $this->assertSame(1, $this->countIn($html, ">{$label}<"), "Tile [{$label}] should show exactly once.");
        }
        // Only managers assign shows, so packers get no always-zero tile.
        $this->assertSame(0, $this->countIn($html, '>Unassigned<'));

        // Every link the two blocks had is still there.
        $this->assertStringContainsString(\App\Filament\Resources\FulfillmentResource::getUrl('index'), $html);
        $this->assertStringContainsString(\App\Filament\Pages\FulfillmentReports::getUrl(panel: 'admin'), $html);
        $this->assertStringContainsString('Open Fulfillment Center', $html);
    }

    public function test_manager_sees_each_tile_once_including_unassigned(): void
    {
        $this->withoutFulfillmentHome();
        $manager = User::factory()->create();
        $manager->assignRole('fulfillment_admin');
        $this->actingAs($manager->fresh());

        $html = Livewire::test(DashboardImproved::class)->assertOk()->assertNoRedirect()->html();

        $this->assertSame(1, $this->countIn($html, 'Fulfillment Command Center'));
        foreach ([...self::TILES, 'Unassigned'] as $label) {
            $this->assertSame(1, $this->countIn($html, ">{$label}<"), "Tile [{$label}] should show exactly once.");
        }
        $this->assertStringContainsString(\App\Filament\Pages\FulfillmentOperations::getUrl(), $html);

        $page = $this->get(DashboardImproved::getUrl())->assertOk()->getContent();
        $this->assertSame(1, $this->countIn($page, '>Fulfillment Operations<'));
        $this->assertSame(1, $this->countIn($page, '>Open shipments<'));
    }

    public function test_admin_dashboard_has_no_fulfillment_hero(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $this->actingAs($admin->fresh());

        $html = Livewire::test(DashboardImproved::class)->assertOk()->html();

        $this->assertSame(0, $this->countIn($html, 'data-vx-workspace="fulfillment"'));
        $this->assertSame(0, $this->countIn($html, 'My Packing Workspace'));
        $this->assertSame(0, $this->countIn($html, 'Fulfillment Command Center'));
    }
}
