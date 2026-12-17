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
}
