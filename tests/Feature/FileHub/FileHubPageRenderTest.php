<?php

namespace Tests\Feature\FileHub;

use App\Filament\Pages\FileHub;
use App\FileHub\FileHubAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Every view, tab and dialog of the page renders, for each kind of preview. */
class FileHubPageRenderTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
        $this->enableAdminModules([...\App\Support\AdminModules::enabledSlugs(), 'files']);
    }

    public function test_phone_grid_shows_recent_documents_and_upload_access_choices(): void
    {
        $folder = $this->folder('Fulfillment');
        $guide = $this->file($folder, 'Packing guide.pdf', "%PDF-1.4\n%%EOF\n");
        FileHubAccess::flush();
        $page = Livewire::actingAs($this->owner)->test(FileHub::class)
            ->call('setView', 'grid')->assertDontSee('Recent files')
            ->call('openDocument', $guide->id)->call('closeDocument')
            ->assertSee('Recent files')->assertSee('Packing guide.pdf');

        $page->call('startUpload', 2)->call('setPickMode', 'custom')
            ->assertSee('Destination')->assertSee('Roles')->assertSee('People')
            ->call('closeModal')->assertDispatched('file-hub-upload-cancel');
    }

    public function test_sections_views_tabs_and_dialogs_render(): void
    {
        $company = $this->folder('Company');
        $sub = $this->folder('Policies', $company);
        $docs = [
            'txt' => $this->file($company, 'notes.txt', "Line one\nLine two"),
            'md' => $this->file($company, 'readme.md', "# Title\n\n- item"),
            'csv' => $this->file($company, 'stock.csv', "sku,qty\nA-1,4\nB-2,9"),
            'pdf' => $this->file($company, 'guide.pdf', "%PDF-1.4\n%%EOF\n"),
            'png' => $this->file($company, 'logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==')),
            'xlsx' => $this->file($company, 'budget.xlsx', $this->xlsx()),
        ];
        FileHubAccess::flush();

        $page = Livewire::actingAs($this->owner)->withQueryParams(['folder' => $company->id])->test(FileHub::class)
            ->assertOk()->assertSee('notes.txt')->assertSee('Policies');

        $page->assertSet('view', 'list')->assertSee('Shared with')->assertSee('Manage access')
            ->assertSee('budget.xlsx')->call('toggleGroup', 'f')->assertSet('selected', ['f:'.$sub->id])
            ->call('toggleGroup', 'f')->assertSet('selected', [])
            ->set('sort', 'name_desc')->assertSeeInOrder(['stock.csv', 'budget.xlsx'])
            ->call('setView', 'grid')->assertSeeHtml('vxfh-grid')
            ->call('setView', 'list')->assertOk();

        foreach (array_keys(FileHub::SECTIONS) as $section) {
            $page->call('openSection', $section)->assertOk();
        }
        $page->call('openSection', 'all')->call('openFolder', $company->id);

        foreach ($docs as $kind => $doc) {
            $page->call('openDocument', $doc->id)->assertOk()->assertSet('doc', $doc->id);
            foreach (['preview', 'details', 'versions', 'activity', 'access'] as $tab) {
                $page->call('setDetailTab', $tab)->assertOk();
            }
            $page->call('setDetailTab', 'preview');
        }
        $page->call('openDocument', $docs['csv']->id)->assertSee('A-1');
        $page->call('openDocument', $docs['xlsx']->id)->assertSee('Rent');
        $page->call('closeDocument');

        $key = 'd:'.$docs['txt']->id;
        $page->call('startNewFolder')->assertOk()
            ->call('closeModal')->call('startRename', $key)->assertOk()
            ->call('closeModal')->call('startDetails', $key)->assertOk()
            ->call('closeModal')->call('startMove', $key)->assertOk()
            ->call('closeModal')->call('startMove', $key, true)->assertOk()
            ->call('closeModal')->call('startShare', $key)->assertOk()
            ->call('closeModal')->call('startAccess', $key)->assertOk()
            ->call('closeModal')->call('startAccess', 'f:'.$sub->id)->assertOk()
            ->call('closeModal')->call('toggleSelect', $key)->call('selectAll')->assertOk();
    }

    public function test_an_empty_hub_offers_the_suggested_folders(): void
    {
        Livewire::actingAs($this->owner)->test(FileHub::class)
            ->assertOk()
            ->call('createSuggestedFolders')
            ->assertSee('Accounting')
            ->assertSee('Fulfillment');
    }

    private function xlsx(): string
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Budget')->fromArray([['Item', 'Amount'], ['Rent', 1200]]);
        $path = tempnam(sys_get_temp_dir(), 'fhx').'.xlsx';
        (new Xlsx($book))->save($path);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}
