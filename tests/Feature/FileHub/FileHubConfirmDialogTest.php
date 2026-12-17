<?php

namespace Tests\Feature\FileHub;

use App\Filament\Pages\FileHub;
use App\Models\FileHubDocument;
use Livewire\Livewire;
use Tests\TestCase;

/** Archive and version restore ask in the page's own dialog, then act only on confirm. */
class FileHubConfirmDialogTest extends TestCase
{
    use FileHubTestHelpers;
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
    }

    public function test_archive_asks_first_and_cancel_changes_nothing(): void
    {
        $folder = $this->folder('Policies');
        $doc = $this->file($folder, 'handbook.txt');

        $page = Livewire::actingAs($this->owner)->withQueryParams(['folder' => $folder->id])->test(FileHub::class)
            ->call('startArchive', 'd:'.$doc->id)
            ->assertSet('modal', 'archive')
            ->assertSee('Archive handbook')
            ->call('closeModal');

        $this->assertNull($doc->fresh()->archived_at);

        $page->call('startArchive', 'd:'.$doc->id)->call('confirmArchive')->assertSet('modal', null);
        $this->assertNotNull($doc->fresh()->archived_at);
    }

    public function test_version_restore_asks_first(): void
    {
        $folder = $this->folder('Policies');
        $doc = $this->file($folder, 'handbook.txt');
        $first = $doc->versions()->get()->last();

        Livewire::actingAs($this->owner)->withQueryParams(['folder' => $folder->id, 'doc' => $doc->id])->test(FileHub::class)
            ->call('startRestoreVersion', $first->id)
            ->assertSet('modal', 'restore-version')
            ->assertSee('Restore version '.$first->version_number)
            ->call('closeModal')
            ->assertSet('confirmVersion', null);
    }

    public function test_page_has_no_browser_confirm_left(): void
    {
        foreach (glob(resource_path('views/filament/pages/{file-hub.blade.php,partials/file-hub-*.blade.php}'), GLOB_BRACE) as $view) {
            $this->assertStringNotContainsString('wire:confirm', file_get_contents($view), basename($view));
        }
    }
}
