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

    public function test_inactive_packer_does_not_see_old_dashboard_or_work_links(): void
    {
        $packer = User::factory()->create();
        $packer->assignRole('fulfillment');
        $packer->streamer()->update(['status' => 'inactive']);
        $this->actingAs($packer->fresh());
        $this->assertFalse(\App\Filament\Pages\FulfillmentHome::canAccess());

        Livewire::test(DashboardImproved::class)->assertOk()->assertNoRedirect()
            ->assertSee('Packing workspace unavailable')
            ->assertDontSee('Open my fulfillment queue')->assertDontSee('My Packing Workspace');
    }

    public function test_legacy_worker_profile_repair_and_old_role_list_open_the_actual_dashboard(): void
    {
        $packer = User::factory()->create();
        $packer->assignRole('fulfillment');
        $packer->streamer()->delete();
        $inactive = User::factory()->create();
        $inactive->assignRole('fulfillment');
        $inactive->streamer()->update(['status' => 'inactive']);
        $inactiveId = $inactive->streamer()->value('id');
        $other = User::factory()->create();

        $this->actingAs($packer->fresh());
        $this->get(\App\Filament\Pages\FulfillmentHome::getUrl())->assertForbidden();

        $migration = require database_path('migrations/2026_12_29_151900_restore_missing_fulfillment_profiles.php');
        $migration->up();
        $migration->up();
        $this->assertSame(1, $packer->streamer()->count());
        $this->assertSame('active', $packer->streamer()->value('status'));
        $this->assertSame('inactive', $inactive->streamer()->value('status'));
        $this->assertSame($inactiveId, $inactive->streamer()->value('id'));
        $this->assertFalse($other->streamer()->exists());

        // An older allow-list named its dashboard but not the new home.
        \App\Support\NavVisibility::setVisibleForRole('fulfillment', [DashboardImproved::class]);
        \App\Support\NavVisibility::setHiddenForRole('fulfillment', []);
        $this->actingAs($packer->fresh());
        $home = \App\Filament\Pages\FulfillmentHome::getUrl();
        $this->get('/admin')->assertRedirect($home);
        $this->get($home)->assertOk()->assertSee('data-vx-page="fulfillment-worker"', false)
            ->assertSee('My assigned shows')->assertSee('Open packing pool');

        // Deliberate restrictions still take precedence.
        \App\Support\NavVisibility::setHiddenForRole('fulfillment', [\App\Filament\Pages\FulfillmentHome::class]);
        $this->get($home)->assertForbidden();
        $this->get('/admin')->assertOk()->assertSee('Packing workspace unavailable');
        \App\Support\NavVisibility::flushMemo();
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
