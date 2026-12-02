<?php
namespace Tests\Feature\Reliability;

use App\Filament\Pages\HelpCenter;
use App\Models\User;
use App\Support\GuidedHelp;
use App\Support\NavVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GuidedHelpTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_read_pdfs_inside_help_without_walkthrough_cards(): void
    {
        Role::findOrCreate('admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('admin');
        $this->actingAs($user);
        NavVisibility::flushMemo();
        Livewire::test(HelpCenter::class)->assertOk()->assertSee('PDF guides')->assertDontSee('Start walkthrough')->assertDontSee('Interactive walkthroughs');
        // The reader is a full-screen overlay, so it opens only on request and closes cleanly.
        Livewire::test(HelpCenter::class)->assertDontSee('data-vx-flipbook', false)
            ->call('selectGuide', 'admin')->assertSee('data-vx-flipbook', false)
            ->call('closeReader')->assertSet('guide', null)->assertDontSee('data-vx-flipbook', false);
        $response = $this->get('/admin/guides/admin')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(filesize(resource_path('guides/admin-guide.pdf')), $response->baseResponse->getFile()->getSize());
        $this->get('/admin/guides/streamer?download=1')->assertOk();
    }

    public function test_streamer_cannot_read_admin_pdf_or_admin_tour(): void
    {
        Role::findOrCreate('streamer', 'web');
        $user = User::factory()->create();
        $user->assignRole('streamer');
        $this->actingAs($user);
        NavVisibility::flushMemo();
        $this->assertArrayHasKey('streamer', GuidedHelp::documents());
        $this->assertArrayNotHasKey('admin', GuidedHelp::documents());
        $this->assertArrayNotHasKey('users', GuidedHelp::tours());
        $this->get('/admin/guides/admin')->assertForbidden();
        $this->get('/admin/guides/../../.env')->assertNotFound();
        $response = $this->get('/admin/guides/streamer')->assertOk();
        $this->assertSame(filesize(resource_path('guides/streamer-guide.pdf')), $response->baseResponse->getFile()->getSize());
    }

    public function test_inventory_pdf_and_reader_follow_inventory_access(): void
    {
        $this->enableAdminModules();
        Role::findOrCreate('admin','web');
        $admin=User::factory()->create(); $admin->assignRole('admin'); $this->actingAs($admin);
        NavVisibility::flushMemo();
        Livewire::test(HelpCenter::class)->call('selectGuide','inventory')
            ->assertSet('guide','inventory')->assertSee('Inventory receiving')->assertSee('aria-modal',false)->assertSee('data-vx-flipbook',false)->assertSee('admin/guides/inventory',false)->assertSee('Plain PDF');
        $this->get('/admin/guides/inventory')->assertOk()->assertHeader('content-type','application/pdf');
        $this->get('/admin/guides/inventory?download=1')->assertOk()->assertHeader('content-disposition','attachment; filename=inventory-guide.pdf');
        Role::findOrCreate('streamer','web');
        $streamer=User::factory()->create(); $streamer->assignRole('streamer'); $this->actingAs($streamer);
        NavVisibility::flushMemo();
        $this->assertArrayNotHasKey('inventory',GuidedHelp::documents());
        $this->get('/admin/guides/inventory')->assertForbidden();
        Livewire::test(HelpCenter::class,['guide'=>'admin'])->assertDontSee('Admin, users &amp; payroll',false);
    }

    public function test_admin_manual_contains_search_navigation_and_troubleshooting(): void
    {
        Role::findOrCreate('admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('admin');
        $this->actingAs($user);
        NavVisibility::flushMemo();

        $this->get('/admin/help-guides?article=troubleshoot.stock')
            ->assertOk()
            ->assertSee('vx-help-search', false)
            ->assertSee('vx-manual-contents', false)
            ->assertSee('Stock quantity or average cost looks wrong')
            ->assertSee('Print article')
            ->assertSee('Previous')
            ->assertSee('Next')
            ->assertSee('Field &amp; action reference', false)
            ->assertDontSee('That article is not available in your manual');
    }

    public function test_streamer_manual_does_not_render_admin_only_troubleshooting(): void
    {
        Role::findOrCreate('streamer', 'web');
        $user = User::factory()->create();
        $user->assignRole('streamer');
        $this->actingAs($user);
        NavVisibility::flushMemo();

        $this->get('/admin/help-guides?article=troubleshoot.stock')
            ->assertOk()
            ->assertSee('That article is not available in your manual')
            ->assertDontSee('Stock quantity or average cost looks wrong')
            ->assertDontSee('Setting up payroll')
            ->assertSee('Your show reports');

        $this->get('/admin/help-guides?article=page.my-reports')
            ->assertOk()
            ->assertDontSee('That article is not available in your manual')
            ->assertSee('Your show reports');
    }

    public function test_pdf_routes_require_login(): void
    {
        $this->get('/admin/guides/admin')->assertRedirect();
        $this->get('/admin/guides/inventory')->assertRedirect();
    }
}
