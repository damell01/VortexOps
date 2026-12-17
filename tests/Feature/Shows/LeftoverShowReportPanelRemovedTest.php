<?php

namespace Tests\Feature\Shows;

use App\Filament\Resources\ShowResource\Pages\ListShows;
use App\Models\Show;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Shows list used to mount a "Show report" side panel that nothing on
 * the page opened. Its methods had no permission checks (it created a
 * pending report for any show id it was handed, and its nested inventory
 * mapper rewrote any order's item), so it was removed outright.
 */
class LeftoverShowReportPanelRemovedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAdminModules();
        $owner = User::firstWhere('email', config('app.owner_email'))
            ?? User::factory()->create(['email' => config('app.owner_email')]);
        $this->actingAs($owner->fresh());
    }

    public function test_shows_list_renders_without_the_leftover_panel(): void
    {
        Show::create(['title' => 'Friday Breaks', 'show_date' => today(), 'status' => 'scheduled']);

        $html = Livewire::test(ListShows::class)->assertOk()->html();

        $this->assertStringNotContainsString('show-log-panel-container', $html);
        $this->assertStringNotContainsString('show-streamer-log-panel', $html);
        $this->assertStringNotContainsString('inventory-item-mapper', $html);
        $this->assertStringNotContainsString('open_log', $html);

        $this->get(\App\Filament\Resources\ShowResource::getUrl('index'))->assertOk()
            ->assertDontSee('show-log-panel-container', false);
    }

    public function test_the_panel_and_its_mapper_no_longer_exist_as_components(): void
    {
        // Checked by file rather than class_exists(): a stale optimized
        // classmap would still name the class until composer dumps again.
        $this->assertFileDoesNotExist(app_path('Livewire/ShowStreamerLogPanel.php'));
        $this->assertFileDoesNotExist(app_path('Livewire/InventoryItemMapper.php'));
        $this->assertFalse(view()->exists('livewire.show-streamer-log-panel'));
        $this->assertFalse(view()->exists('livewire.inventory-item-mapper'));

        foreach (['show-streamer-log-panel', 'inventory-item-mapper'] as $name) {
            $mounted = true;
            try {
                Livewire::test($name);
            } catch (\Throwable) {
                $mounted = false;
            }
            $this->assertFalse($mounted, "Livewire component [{$name}] still mounts.");
        }
    }
}
