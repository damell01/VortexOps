<?php

namespace Tests\Feature\FileHub;

use App\Filament\Pages\FileHub;
use App\FileHub\FileHubAccess;
use App\Models\FileHubDocument;
use App\Models\FileHubFolder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Drive-style screen: files at the top level, the "+ New" menu and the
 * who-can-see picker in New folder, Upload and Access. Each test checks the
 * result on the server, not only what the page shows.
 */
class FileHubDrivePageTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
        $this->enableAdminModules([...\App\Support\AdminModules::enabledSlugs(), 'files']);
    }

    private function rootFile(string $name, ?array $choice = null): FileHubDocument
    {
        $doc = $this->hub->upload($this->admin, null, UploadedFile::fake()->createWithContent($name, 'hello'), choice: $choice);
        FileHubAccess::flush();

        return $doc;
    }

    public function test_the_top_level_shows_only_the_files_and_folders_a_person_can_open(): void
    {
        $this->rootFile('board-minutes.txt');
        $this->rootFile('stream-handbook.txt', ['mode' => 'custom', 'roles' => [$this->roleId('streamer') => 'view']]);
        $hidden = $this->folder('Leadership');
        $this->grant($hidden, ['admin' => ['view' => true, 'download' => true, 'upload' => true, 'manage' => true]]);
        $streams = $this->folder('Stream kits', $hidden);
        $this->grant($streams, ['streamer' => ['view' => true]]);

        Livewire::actingAs($this->streamer)->test(FileHub::class)->assertOk()
            ->assertSee('stream-handbook.txt')
            ->assertSee('Stream kits')
            ->assertDontSee('board-minutes.txt')
            ->assertDontSee('Leadership')
            // Streamers can't add at the top level, so there is no New menu here.
            ->assertDontSeeHtml('vxfh-new-btn');

        Livewire::actingAs($this->fulfillment)->test(FileHub::class)->assertOk()
            ->assertDontSee('stream-handbook.txt')
            ->assertDontSee('board-minutes.txt')
            ->assertDontSee('Stream kits');

        Livewire::actingAs($this->admin)->test(FileHub::class)->assertOk()
            ->assertSee('board-minutes.txt')
            ->assertSee('stream-handbook.txt')
            ->assertSee('Leadership')
            ->assertSeeHtml('vxfh-new-btn')
            ->assertSeeHtml('data-ask-access="1"');
    }

    public function test_new_folder_with_a_chosen_role(): void
    {
        Livewire::actingAs($this->admin)->test(FileHub::class)
            ->call('startNewFolder')
            ->assertSet('modal', 'folder')
            ->assertSet('pickMode', 'admins')
            ->assertSee('Choose roles and people')
            ->set('formName', 'Stream kits')
            ->call('setPickMode', 'custom')
            ->set('pickRoles.'.$this->roleId('streamer'), 'view')
            ->call('createFolder')
            ->assertSet('modal', null);

        $folder = FileHubFolder::where('name', 'Stream kits')->firstOrFail();
        $this->assertNull($folder->parent_id);
        FileHubAccess::flush();
        $this->assertTrue(FileHubAccess::for($this->streamer)->folder($folder)->view);
        $this->assertFalse(FileHubAccess::for($this->streamer)->folder($folder)->download);
        $this->assertFalse(FileHubAccess::for($this->fulfillment)->folder($folder)->view);
    }

    public function test_inside_a_folder_the_picker_defaults_to_the_folders_access(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['admin' => ['view' => true, 'download' => true, 'upload' => true, 'manage' => true], 'streamer' => ['view' => true]]);

        Livewire::actingAs($this->admin)->withQueryParams(['folder' => $company->id])->test(FileHub::class)
            ->assertSeeHtml('data-ask-access="1"')
            ->call('startUpload', 1)
            ->assertSet('pickMode', 'inherit')
            ->assertSee('Same as Company')
            ->assertSee('Streamer (Can view)')
            ->call('confirmUpload')
            ->assertDispatched('file-hub-upload-go', access: ['mode' => 'inherit', 'roles' => [], 'users' => []])
            ->call('startNewFolder')
            ->assertSet('pickMode', 'inherit')
            ->set('formName', 'Clips')
            ->call('createFolder');

        $this->assertTrue((bool) FileHubFolder::where('name', 'Clips')->firstOrFail()->inherits_permissions);
    }

    public function test_someone_who_can_only_upload_gets_no_picker_and_follows_the_folder(): void
    {
        $shared = $this->folder('Shared');
        $this->grant($shared, ['streamer' => ['view' => true, 'download' => true, 'upload' => true]]);

        Livewire::actingAs($this->streamer)->withQueryParams(['folder' => $shared->id])->test(FileHub::class)
            ->assertSeeHtml('data-ask-access="0"')
            ->call('startNewFolder')
            ->assertDontSee('Choose roles and people')
            ->assertSee('It follows the access of Shared')
            // Even a crafted request can't pick access here: the choice is ignored.
            ->set('formName', 'Clips')
            ->set('pickMode', 'custom')
            ->set('pickRoles.'.$this->roleId('fulfillment'), 'view')
            ->call('createFolder')
            // Nothing to ask for uploads either: files go straight up, following the folder.
            ->call('startUpload', 1)
            ->assertSet('modal', null)
            ->assertDispatched('file-hub-upload-go', access: null);

        $clips = FileHubFolder::where('name', 'Clips')->firstOrFail();
        FileHubAccess::flush();
        $this->assertTrue((bool) $clips->inherits_permissions);
        $this->assertFalse(FileHubAccess::for($this->fulfillment)->folder($clips)->view);
    }

    public function test_the_upload_dialog_hands_the_access_choice_to_the_uploader(): void
    {
        $streamerRole = $this->roleId('streamer');
        $page = Livewire::actingAs($this->admin)->test(FileHub::class)
            ->call('startUpload', 2)
            ->assertSet('modal', 'upload')
            ->assertSet('pendingUploads', 2)
            ->assertSee('Upload 2 files')
            ->call('setPickMode', 'custom')
            ->set('pickAddUser', (string) $this->accounting->id)
            ->assertSet('pickUsers', [$this->accounting->id => 'view'])
            ->set('pickUsers.'.$this->accounting->id, 'download')
            ->set('pickRoles.'.$streamerRole, 'view')
            ->call('confirmUpload')
            ->assertSet('modal', null);

        $sent = null;
        $page->assertDispatched('file-hub-upload-go', function (string $name, array $params) use (&$sent) {
            $sent = $params['access'] ?? null;

            return true;
        });
        $this->assertSame(['mode' => 'custom', 'roles' => [$streamerRole => 'view'], 'users' => [$this->accounting->id => 'download']], $sent);

        // What the uploader sends with each file goes through the upload route, which applies it.
        $this->actingAs($this->admin)->post(route('file-hub.upload'), [
            'file' => UploadedFile::fake()->createWithContent('kit.txt', 'hello'),
            'access' => $sent,
        ])->assertOk();
        $doc = FileHubDocument::where('name', 'kit.txt')->firstOrFail();
        $this->assertNull($doc->folder_id);
        $this->assertTrue($this->sees($this->streamer, $doc));
        $this->assertTrue(FileHubAccess::for($this->accounting)->document($doc)->download);
        $this->assertFalse($this->sees($this->fulfillment, $doc));
    }

    public function test_cancelling_the_upload_dialog_drops_the_waiting_files(): void
    {
        Livewire::actingAs($this->admin)->test(FileHub::class)
            ->call('startUpload', 1)
            ->assertSet('modal', 'upload')
            ->call('closeModal')
            ->assertSet('modal', null)
            ->assertDispatched('file-hub-upload-cancel')
            ->assertNotDispatched('file-hub-upload-go');
    }

    public function test_the_access_dialog_saves_a_named_person(): void
    {
        $doc = $this->rootFile('payroll-calendar.txt');
        $key = 'd:'.$doc->id;

        $page = Livewire::actingAs($this->admin)->test(FileHub::class)
            ->call('startAccess', $key)
            ->assertSet('modal', 'access')
            ->assertSet('pickMode', 'admins')
            ->call('setPickMode', 'custom')
            ->set('pickAddUser', (string) $this->streamer->id)
            ->set('pickUsers.'.$this->streamer->id, 'download')
            ->call('saveAccess')
            ->assertSet('modal', null);

        FileHubAccess::flush();
        $this->assertTrue(FileHubAccess::for($this->streamer)->document($doc->fresh())->download);
        $this->assertFalse($this->sees($this->fulfillment, $doc));
        $this->assertFalse($this->sees($this->person('another-streamer@example.test', 'streamer'), $doc));

        // Opening it again shows the saved person, and the drawer's Access tab names them.
        $page->call('startAccess', $key)
            ->assertSet('pickMode', 'custom')
            ->assertSet('pickUsers', [$this->streamer->id => 'download'])
            ->assertSet('pickRoles.'.$this->roleId('admin'), 'manage')
            ->call('closeModal')
            ->call('openDocument', $doc->id)
            ->call('setDetailTab', 'access')
            ->assertSee($this->streamer->name)
            ->assertSee('Files');
    }

    public function test_admins_can_move_an_item_to_the_top_level_and_others_cannot(): void
    {
        $folder = $this->folder('Company');
        $all = ['view' => true, 'download' => true, 'upload' => true, 'manage' => true];
        $this->grant($folder, ['streamer' => $all, 'admin' => $all]);
        $doc = $this->file($folder, 'guide.txt');

        Livewire::actingAs($this->streamer)->withQueryParams(['folder' => $folder->id])->test(FileHub::class)
            ->call('startMove', 'd:'.$doc->id)
            ->assertDontSee('Files (top level)')
            ->set('moveTarget', FileHub::MOVE_TO_TOP)
            ->call('confirmMove');
        $this->assertSame($folder->id, (int) $doc->fresh()->folder_id);

        Livewire::actingAs($this->admin)->withQueryParams(['folder' => $folder->id])->test(FileHub::class)
            ->call('startMove', 'd:'.$doc->id)
            ->assertSee('Files (top level)')
            ->set('moveTarget', FileHub::MOVE_TO_TOP)
            ->call('confirmMove')
            ->assertSet('modal', null);
        $this->assertNull($doc->fresh()->folder_id);
        // It kept who could see it before the move.
        $this->assertTrue($this->sees($this->streamer, $doc));
    }

    public function test_cards_and_rows_open_their_menu_on_right_click(): void
    {
        $this->rootFile('notes.txt');

        Livewire::actingAs($this->admin)->test(FileHub::class)
            ->assertSeeHtml('x-on:contextmenu.prevent')
            ->assertSeeHtml('x-on:vxfh-menu.window')
            ->call('setView', 'list')
            ->assertSeeHtml('x-on:contextmenu.prevent');
    }

    public function test_file_browsing_is_paginated_and_search_resets_the_page(): void
    {
        for ($i = 1; $i <= 38; $i++) {
            $this->rootFile(sprintf('page-file-%02d.txt', $i));
        }

        $page = Livewire::actingAs($this->admin)->test(FileHub::class)
            ->assertSee('Page 1 of 2')
            ->assertSee('page-file-01.txt')
            ->assertDontSee('page-file-38.txt')
            ->call('selectAll')
            ->assertSet('selected', fn ($keys) => count($keys) === 36)
            ->call('goToBrowsePage', 2)
            ->assertSet('selected', [])
            ->assertSee('page-file-38.txt')
            ->assertDontSee('page-file-01.txt')
            ->set('q', 'page-file-01')
            ->assertSet('browsePage', 1)
            ->assertSee('page-file-01.txt')
            ->assertDontSee('page-file-38.txt');
    }

    public function test_picker_accepts_multiple_people_in_one_choice(): void
    {
        $page = Livewire::actingAs($this->admin)->test(FileHub::class)
            ->call('startUpload', 1)
            ->call('setPickMode', 'custom')
            ->assertSee('Roles')
            ->assertSee('Select all')
            ->assertSee('Whole role access')
            ->assertSee($this->accounting->name)
            ->assertSee($this->fulfillment->name)
            ->set('pickUsers', [$this->accounting->id => 'download', $this->fulfillment->id => 'view', $this->streamer->id => ''])
            ->call('confirmUpload')
            ->assertSet('modal', null);

        $page->assertDispatched('file-hub-upload-go', access: [
            'mode' => 'custom', 'roles' => [], 'users' => [$this->accounting->id => 'download', $this->fulfillment->id => 'view'],
        ]);
    }

}
