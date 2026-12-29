<?php

namespace Tests\Feature\Ui;

use App\Models\Streamer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The desktop menu and the phone menu are built from the same groups: the
 * phone sheet is included from the desktop menu and reads its variables. These
 * tests render both, as the people who use them, and split the output so each
 * menu is checked on its own.
 */
class NavigationMenusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.owner_email' => 'owner@example.test']);
        $this->enableAdminModules();
        foreach (['admin', 'super_admin', 'fulfillment', 'fulfillment_admin', 'streamer'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function owner(): User
    {
        return User::factory()->create(['email' => 'owner@example.test']);
    }

    private function withRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user->fresh();
    }

    private function fulfillmentMember(): User
    {
        $user = $this->withRole('fulfillment');
        Streamer::create(['name' => 'Packer', 'user_id' => $user->id, 'status' => 'active']);

        return $user->fresh();
    }

    /** @return array{0:string,1:string} desktop menu, phone menu */
    private function menus(User $user): array
    {
        $this->actingAs($user);
        $html = view('filament.components.desktop-mega-nav')->render();
        $at = strpos($html, 'class="vx-mobile-menu"');
        $this->assertNotFalse($at, 'The phone menu is rendered with the desktop menu.');

        return [substr($html, 0, $at), substr($html, $at)];
    }

    /** The labels of a menu's group buttons and links, in order. */
    private function labels(string $menu): array
    {
        preg_match_all('#<span>([^<]+)</span>#', $menu, $m);

        return array_map(fn ($s) => html_entity_decode(trim($s)), $m[1]);
    }

    public function test_owner_and_admins_get_the_fulfillment_menu_on_a_phone_as_on_desktop(): void
    {
        foreach (['owner' => $this->owner(), 'admin' => $this->withRole('admin')] as $who => $user) {
            [$desktop, $phone] = $this->menus($user);
            $this->assertStringContainsString('Ready to Pack', $desktop, "{$who}: desktop Fulfillment menu");
            $this->assertStringContainsString('Ready to Pack', $phone, "{$who}: phone Fulfillment menu");
        }
    }

    public function test_fulfillment_center_is_not_listed_twice_for_fulfillment_admins(): void
    {
        [$desktop, $phone] = $this->menus($this->withRole('fulfillment_admin'));
        foreach (['desktop' => $desktop, 'phone' => $phone] as $where => $menu) {
            $labels = $this->labels($menu);
            $this->assertContains('Ready to Pack', $labels, "{$where}: Ready to Pack is listed");
            $this->assertNotContains('Fulfillment Center', $labels, "{$where}: Fulfillment Center only redirected to Ready to Pack");
            $this->assertSame(1, count(array_keys($labels, 'Ready to Pack', true)), "{$where}: listed once");
        }
    }

    public function test_fulfillment_members_keep_their_fulfillment_menu_on_both(): void
    {
        [$desktop, $phone] = $this->menus($this->fulfillmentMember());
        $this->assertStringContainsString('Ready to Pack', $desktop);
        $this->assertStringContainsString('Ready to Pack', $phone);
    }

    public function test_built_pages_that_had_no_link_are_in_the_menus_for_who_may_open_them(): void
    {
        $owner = $this->owner();
        [$desktop, $phone] = $this->menus($owner);
        foreach (['desktop' => $desktop, 'phone' => $phone] as $where => $menu) {
            foreach (['Whatnot Sync Monitor', 'No-Show Cleanup', 'AI Operations', 'Velocity Analytics'] as $label) {
                $this->assertContains($label, $this->labels($menu), "owner, {$where}: {$label}");
            }
            $this->assertNotContains('TV Whiteboard', $this->labels($menu), "owner, {$where}");
        }
        // The sync monitor is one of the owner's tools, not the shared Admin list.
        $this->assertMatchesRegularExpression('#<details class="vx-owner-tools">(?:(?!</details>).)*Whatnot Sync Monitor#s', $desktop);
        // The legacy whiteboard route is tested directly below, but no menu exposes it.

        // Admins: everything but the owner's sync monitor and the super-admin cleanup.
        [$desktop, $phone] = $this->menus($this->withRole('admin'));
        foreach (['desktop' => $desktop, 'phone' => $phone] as $where => $menu) {
            $labels = $this->labels($menu);
            foreach (['AI Operations', 'Velocity Analytics'] as $label) {
                $this->assertContains($label, $labels, "admin, {$where}: {$label}");
            }
            $this->assertNotContains('TV Whiteboard', $labels, "admin, {$where}");
            $this->assertNotContains('Whatnot Sync Monitor', $labels, "admin, {$where}");
            $this->assertNotContains('No-Show Cleanup', $labels, "admin, {$where}");
        }

        [$desktop] = $this->menus($this->withRole('super_admin'));
        $this->assertContains('No-Show Cleanup', $this->labels($desktop));
        $this->assertNotContains('Whatnot Sync Monitor', $this->labels($desktop));

        // Packers get their shows, the shared pool and their own report: not the
        // show calendar, team reports, activity, stations or admin tools.
        [$desktop, $phone] = $this->menus($this->fulfillmentMember());
        foreach (['desktop' => $desktop, 'phone' => $phone] as $where => $menu) {
            $labels = $this->labels($menu);
            foreach (['Ready to Pack', 'My Packing Report'] as $label) {
                $this->assertContains($label, $labels, "packer, {$where}: {$label}");
            }
            foreach (['Show Schedule', 'Reports'] as $label) {
                $this->assertNotContains($label, $labels, "packer, {$where}: {$label}");
            }
            $this->assertNotContains('TV Whiteboard', $labels, "packer, {$where}");
            foreach (['AI Operations', 'Velocity Analytics', 'No-Show Cleanup', 'Whatnot Sync Monitor'] as $label) {
                $this->assertNotContains($label, $labels, "packer, {$where}: {$label}");
            }
        }
    }

    public function test_marketplace_sales_is_in_legacy_admin_menus_unless_explicitly_hidden(): void
    {
        $marketplace = \App\Filament\Pages\MarketplaceReconciliation::class;
        $admin = $this->withRole('admin');
        \App\Support\NavVisibility::setVisibleForRole('admin', [\App\Filament\Pages\DashboardImproved::class]);
        [$desktop, $phone] = $this->menus($admin);
        $this->assertContains('Marketplace Sales', $this->labels($desktop));
        $this->assertContains('Marketplace Sales', $this->labels($phone));
        $this->get($marketplace::getUrl(panel:'admin'))->assertOk();
        \App\Support\NavVisibility::setHiddenForRole('admin', [$marketplace]);
        [$desktop, $phone] = $this->menus($admin);
        $this->assertNotContains('Marketplace Sales', $this->labels($desktop));
        $this->assertNotContains('Marketplace Sales', $this->labels($phone));
        $this->get($marketplace::getUrl(panel:'admin'))->assertForbidden();
        $this->actingAs($this->withRole('fulfillment_admin'));
        $this->get($marketplace::getUrl(panel:'admin'))->assertForbidden();
    }

    public function test_the_newly_linked_pages_open_for_those_who_see_the_link(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        foreach ([
            \App\Filament\Pages\WhatnotSyncMonitor::class,
            \App\Filament\Pages\NoShowCleanup::class,
            \App\Filament\Pages\AiOperations::class,
            \App\Filament\Pages\InventoryVelocityAnalytics::class,
        ] as $page) {
            $this->get($page::getUrl(panel: 'admin'))->assertOk();
        }
        $this->get(route('fulfillment.whiteboard'))->assertOk();

        $admin = $this->withRole('admin');
        $this->actingAs($admin);
        $this->get(\App\Filament\Pages\AiOperations::getUrl(panel: 'admin'))->assertOk();
        $this->get(\App\Filament\Pages\InventoryVelocityAnalytics::getUrl(panel: 'admin'))->assertOk();
        $this->get(\App\Filament\Pages\WhatnotSyncMonitor::getUrl(panel: 'admin'))->assertForbidden();
        $this->get(\App\Filament\Pages\NoShowCleanup::getUrl(panel: 'admin'))->assertForbidden();

        $this->actingAs($this->fulfillmentMember());
        $this->get(route('fulfillment.whiteboard'))->assertOk();
        // Stock values: the same audience as Product Insights.
        $this->get(\App\Filament\Pages\InventoryVelocityAnalytics::getUrl(panel: 'admin'))->assertForbidden();
    }
}
