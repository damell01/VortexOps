<?php

namespace Tests\Feature\FileHub;

use App\Filament\Pages\FileHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Accounting users may use File Hub (Damell's call, 2026-12-17) while every
 * other limit on them stays: only the File Hub page, its file routes and
 * Livewire updates for the File Hub page get through.
 */
class FileHubAccountingAccessTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
        $this->enableAdminModules([...\App\Support\AdminModules::enabledSlugs(), 'files']);
    }

    public function test_accounting_users_can_open_file_hub_and_their_files(): void
    {
        $this->hub->createSuggestedFolders($this->owner);
        $accounting = \App\Models\FileHubFolder::whereNull('parent_id')->where('name', 'Accounting')->firstOrFail();
        $doc = $this->file($accounting, 'q4-summary.txt', 'numbers');

        $page = $this->actingAs($this->accounting)->get(FileHub::getUrl(['folder' => $accounting->id], panel: 'admin'))->assertOk();
        $page->assertSee('q4-summary.txt')->assertSee('Files');

        $this->actingAs($this->accounting)->get(route('file-hub.download', $doc->id))->assertOk();
    }

    public function test_livewire_updates_reach_only_the_file_hub_page(): void
    {
        $html = $this->actingAs($this->accounting)->get(FileHub::getUrl(panel: 'admin'))->assertOk()->getContent();
        $snapshots = $this->snapshots($html);

        $this->update($snapshots[FileHub::class], 'setView', ['list'])->assertOk();

        $other = collect($snapshots)->except([FileHub::class, \Filament\Livewire\Notifications::class])->first();
        $this->assertNotNull($other, 'The page should render other components to test against.');
        $this->update($other, '$refresh', [])->assertForbidden();

        // Mixing a File Hub update with another component's is refused as a whole.
        $this->postJson('/'.$this->updateUrl(), ['components' => [
            ['snapshot' => $snapshots[FileHub::class], 'updates' => (object) [], 'calls' => []],
            ['snapshot' => $other, 'updates' => (object) [], 'calls' => []],
        ]], ['X-Livewire' => 'true'])->assertForbidden();
    }

    public function test_the_rest_of_the_app_stays_closed_to_accounting_users(): void
    {
        $this->actingAs($this->accounting)->get(\App\Filament\Pages\FileHub::getUrl(panel: 'admin'))->assertOk();
        $this->actingAs($this->accounting)->get('/admin/shows')->assertForbidden();
    }

    /** @return array<string, string> component name => snapshot json */
    private function snapshots(string $html): array
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $m);
        $out = [];
        foreach ($m[1] as $raw) {
            $json = html_entity_decode($raw, ENT_QUOTES);
            $out[json_decode($json, true)['memo']['name']] ??= $json;
        }

        return $out;
    }

    private function updateUrl(): string
    {
        return collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => str_ends_with((string) $r->getName(), 'livewire.update'))->uri();
    }

    private function update(string $snapshot, string $method, array $params)
    {
        return $this->postJson('/'.$this->updateUrl(), ['components' => [[
            'snapshot' => $snapshot, 'updates' => (object) [], 'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
        ]]], ['X-Livewire' => 'true']);
    }
}
