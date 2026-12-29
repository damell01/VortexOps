<?php

namespace Tests\Feature\FileHub;

use App\Filament\Pages\FileHub;
use App\FileHub\FileHubAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * People see only what they can open. A folder they can't open leaves no
 * trace: not in the tree, the breadcrumbs, a file's folder line, search,
 * move targets or the access tab, and no lock badges for non-managers.
 */
class FileHubHiddenTracesTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
        $this->enableAdminModules([...\App\Support\AdminModules::enabledSlugs(), 'files']);
    }

    public function test_revoked_folder_disappears_from_open_page_grid_and_search(): void
    {
        $folder = $this->folder('Private leadership notes');
        $this->grant($folder, ['streamer' => ['view' => true]]);
        $page = Livewire::actingAs($this->streamer)->test(FileHub::class)
            ->call('openFolder', $folder->id)->assertSee('Private leadership notes');
        $this->grant($folder, ['admin' => ['view' => true]]);
        $page->call('$refresh')->assertSet('folder', null)->assertDontSee('Private leadership notes')
            ->call('setView', 'grid')->assertDontSee('Private leadership notes')
            ->set('q', 'leadership')->assertDontSee('Private leadership notes')
            ->call('openFolder', $folder->id)->assertSet('folder', null);
    }

    public function test_a_hidden_parent_leaves_no_trace_anywhere(): void
    {
        $secret = $this->folder('Leadership Vault');
        $this->grant($secret, ['admin' => ['view' => true, 'download' => true, 'upload' => true, 'manage' => true]]);
        $team = $this->folder('Team Docs', $secret);
        $this->grant($team, ['streamer' => ['view' => true, 'download' => true, 'upload' => true, 'manage' => false]]);
        $doc = $this->file($team, 'roster.txt');
        $this->grant($doc, ['streamer' => ['view' => true, 'download' => true, 'upload' => false, 'manage' => false]]);
        $this->file($secret, 'bonuses.txt');
        FileHubAccess::flush();

        $page = Livewire::actingAs($this->streamer)->withQueryParams(['folder' => $team->id])->test(FileHub::class)
            ->assertSee('Team Docs')
            ->assertSee('roster')
            ->assertDontSee('Leadership')
            ->assertDontSee('bonuses')
            ->assertDontSee('Has its own access settings');

        $page->call('openDocument', $doc->id)
            ->assertSee('roster')
            ->assertDontSee('Leadership')
            ->assertDontSeeHtml("setDetailTab('access')");

        // The access tab can't be forced open either.
        $page->call('setDetailTab', 'access')->assertDontSee('Follows the access of')->assertDontSee('own access settings');
        $page->call('closeDocument');

        // Searching for the hidden folder's name finds nothing, from anywhere.
        Livewire::actingAs($this->streamer)->test(FileHub::class)->set('q', 'Leadership')
            ->assertDontSee('roster')->assertDontSee('Leadership Vault');

        // Recent shows the file without naming a folder the person can't open.
        Livewire::actingAs($this->streamer)->withQueryParams(['section' => 'recent'])->test(FileHub::class)
            ->assertSee('roster')->assertDontSee('Leadership');

        // Move targets show paths through visible folders only.
        $page->call('startMove', 'd:'.$doc->id)->assertDontSee('Leadership');
    }

    public function test_people_who_manage_access_still_see_the_lock_badge(): void
    {
        $folder = $this->folder('Policies');
        $this->grant($folder, ['streamer' => ['view' => true, 'download' => true, 'upload' => false, 'manage' => false]]);
        $doc = $this->file($folder, 'pay.txt');
        $this->grant($doc, ['admin' => ['view' => true, 'download' => true, 'upload' => true, 'manage' => true], 'streamer' => ['view' => true, 'download' => false, 'upload' => false, 'manage' => false]]);

        Livewire::actingAs($this->owner)->withQueryParams(['folder' => $folder->id])->test(FileHub::class)
            ->assertSee('Has its own access settings');
        Livewire::actingAs($this->streamer)->withQueryParams(['folder' => $folder->id])->test(FileHub::class)
            ->assertSee('pay')->assertDontSee('Has its own access settings');
    }
}
