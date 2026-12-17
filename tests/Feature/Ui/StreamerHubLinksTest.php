<?php

namespace Tests\Feature\Ui;

use App\Filament\Pages\EndOfStreamForm;
use App\Filament\Pages\Shows;
use App\Filament\Pages\StreamerHub;
use App\Models\Streamer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The Streamer Hub's buttons go where their labels say, and only where you may go. */
class StreamerHubLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAdminModules();
        Role::findOrCreate('streamer', 'web');
        Role::findOrCreate('admin', 'web');
    }

    private function hubFor(string $role): array
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        Streamer::create(['name' => 'Jay', 'user_id' => $user->id, 'status' => 'active']);
        $user = $user->fresh();
        $this->actingAs($user);

        return [$user, $this->get(StreamerHub::getUrl(panel: 'admin'))->assertOk()->getContent()];
    }

    /** The hub's own content, without the menus around it. */
    private function body(string $html): string
    {
        $from = strpos($html, 'Streamer Hub</h1>');
        $to = strpos($html, 'Pro Tips', (int) $from);
        $this->assertNotFalse($from);
        $this->assertNotFalse($to);

        return substr($html, $from, $to - $from);
    }

    public function test_a_streamer_gets_manage_shows_on_the_shows_page_and_one_end_of_stream_link(): void
    {
        [, $html] = $this->hubFor('streamer');
        $body = $this->body($html);

        $this->assertMatchesRegularExpression('#href="'.preg_quote(Shows::getUrl(panel: 'admin'), '#').'"[^>]*>\s*Manage Shows#', $body);
        $eos = 'href="'.EndOfStreamForm::getUrl(panel: 'admin').'"';
        $this->assertSame(1, substr_count($body, $eos), 'End of Stream is linked once');
        // Streamers can't add shows on the Shows page; the hub's own Create Manual Show button covers them.
        $this->assertStringNotContainsString('action=addShow', $body);
        $this->assertStringContainsString('Create Manual Show', $body);
    }

    public function test_people_who_manage_shows_get_a_link_that_opens_add_show(): void
    {
        [$admin, $html] = $this->hubFor('admin');
        $this->assertStringContainsString(e(Shows::getUrl(['action' => 'addShow'], panel: 'admin')), $this->body($html));

        // Filament opens ?action=… with wire:init once the page loads in the browser.
        Livewire::withQueryParams(['action' => 'addShow'])
            ->actingAs($admin)
            ->test(Shows::class)
            ->assertSet('defaultAction', 'addShow')
            ->assertSeeHtml('wire:init="mountAction(')
            ->call('mountAction', 'addShow')
            ->assertActionMounted('addShow');
    }
}
