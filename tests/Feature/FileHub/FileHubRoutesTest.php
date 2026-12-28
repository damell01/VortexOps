<?php

namespace Tests\Feature\FileHub;

use App\Filament\Pages\FileHub;
use App\FileHub\FileHubAccess;
use App\FileHub\FileHubException;
use App\Models\FileHubDocument;
use App\Models\FileHubVersion;
use App\Notifications\VortexAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** Direct links, uploads, versions, moves and the module switch. */
class FileHubRoutesTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
        $this->enableAdminModules([...\App\Support\AdminModules::enabledSlugs(), 'files']);
    }

    public function test_saved_role_menus_do_not_block_files_or_grant_private_documents(): void
    {
        $private = $this->file($this->folder('Restricted'), 'private.txt');
        \Spatie\Permission\Models\Role::findOrCreate('file_reviewer', 'web');
        foreach (['streamer', 'streamer_assistant', 'fulfillment', 'streamer_supervisor', 'accounting', 'file_reviewer'] as $role) {
            \App\Support\NavVisibility::setVisibleForRole($role, []);
            // Old saved menus may still contain File Hub as explicitly hidden.
            \App\Support\NavVisibility::setHiddenForRole($role, [FileHub::class]);
            $user = \App\Models\User::factory()->create()->assignRole($role);
            $this->actingAs($user)->get(FileHub::getUrl(panel: 'admin'))->assertOk()->assertDontSee('private.txt');
            $this->get(route('file-hub.download', $private->id))->assertNotFound();
        }
    }

    public function test_the_page_and_file_links_are_hidden_while_the_module_is_off_except_for_the_owner(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['admin' => ['view' => true, 'download' => true]]);
        $doc = $this->file($company);
        $this->enableAdminModules(array_values(array_diff(\App\Support\AdminModules::enabledSlugs(), ['files'])));

        $this->actingAs($this->admin)->get(FileHub::getUrl(panel: 'admin'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('file-hub.download', $doc->id))->assertNotFound();

        $this->actingAs($this->owner)->get(FileHub::getUrl(panel: 'admin'))->assertOk();
        $this->actingAs($this->owner)->get(route('file-hub.download', $doc->id))->assertOk();
    }

    public function test_every_file_route_answers_404_without_access(): void
    {
        $locked = $this->folder('Accounting');
        $doc = $this->file($locked, 'tax.pdf', "%PDF-1.4\n%%EOF\n");

        $as = $this->actingAs($this->streamer);
        $as->get(route('file-hub.download', $doc->id))->assertNotFound();
        $as->get(route('file-hub.inline', $doc->id))->assertNotFound();
        $as->get(route('file-hub.download', 999999))->assertNotFound();
        $as->post(route('file-hub.zip'), ['ids' => [$doc->id]])->assertNotFound();
        $as->post(route('file-hub.replace', $doc->id), ['file' => UploadedFile::fake()->createWithContent('tax.pdf', "%PDF-1.4\n%%EOF\n")])->assertNotFound();
        $as->post(route('file-hub.upload'), ['folder_id' => $locked->id, 'file' => UploadedFile::fake()->createWithContent('x.txt', 'x')])->assertStatus(422);
        $this->assertSame(1, FileHubDocument::count());
    }

    public function test_view_without_download_can_preview_but_not_download(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true]]);
        $doc = $this->file($company, 'guide.pdf', "%PDF-1.4\n%%EOF\n");

        $this->actingAs($this->streamer)->get(route('file-hub.download', $doc->id))->assertNotFound();
        $this->actingAs($this->streamer)->get(route('file-hub.inline', $doc->id))->assertOk();
    }

    public function test_downloads_are_private_and_logged(): void
    {
        $company = $this->folder('Company');
        $doc = $this->file($company, 'notes.txt', 'hello');

        $response = $this->actingAs($this->owner)->get(route('file-hub.download', $doc->id))->assertOk();
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('hello', $response->streamedContent());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'file_hub', 'event' => 'downloaded', 'subject_id' => $doc->id]);

        // Text files are never served inline, where a browser could run them.
        $this->actingAs($this->owner)->get(route('file-hub.inline', $doc->id))->assertNotFound();
    }

    public function test_the_zip_leaves_out_what_the_person_cannot_download(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true, 'download' => true]]);
        $open = $this->file($company, 'open.txt');
        $secret = $this->file($company, 'secret.txt');
        $this->grant($secret, ['admin' => ['view' => true, 'download' => true]]);

        $response = $this->actingAs($this->streamer)->post(route('file-hub.zip'), ['ids' => [$open->id, $secret->id]])->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'fhz');
        file_put_contents($path, $response->streamedContent() ?: $response->getContent() ?: file_get_contents($response->baseResponse->getFile()->getPathname()));
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) $names[] = $zip->getNameIndex($i);
        $this->assertContains('open.txt', $names);
        $this->assertNotContains('secret.txt', $names);
    }

    public function test_uploads_reject_executables_mismatched_contents_and_large_files(): void
    {
        $company = $this->folder('Company');
        $reject = function (UploadedFile $file) use ($company) {
            try {
                $this->hub->upload($this->owner, $company->id, $file);
                $this->fail('Expected '.$file->getClientOriginalName().' to be rejected.');
            } catch (FileHubException) {
                $this->addToAssertionCount(1);
            }
        };

        $reject(UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;'));
        $reject(UploadedFile::fake()->createWithContent('invoice.pdf.php', '<?php echo 1;'));
        $reject(UploadedFile::fake()->createWithContent('report.exe', 'MZ'));
        $reject(UploadedFile::fake()->createWithContent('fake.pdf', '<?php echo 1;'));
        $reject(UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'));
        config(['filehub.max_upload_mb' => 1]);
        $reject(UploadedFile::fake()->create('big.txt', 2048));

        $this->assertSame(0, FileHubDocument::count());
    }

    public function test_stored_files_get_random_names_on_the_private_disk(): void
    {
        $company = $this->folder('Company');
        $doc = $this->file($company, '../../evil name.txt', 'x');

        $path = (string) FileHubVersion::where('document_id', $doc->id)->value('path');
        $this->assertStringNotContainsString('evil', $path);
        $this->assertStringNotContainsString('..', $path);
        $this->assertStringNotContainsString('/', $doc->name);
        \Illuminate\Support\Facades\Storage::disk('file_hub')->assertExists($path);
    }

    public function test_versions_replace_and_restore(): void
    {
        $company = $this->folder('Company');
        $doc = $this->file($company, 'plan.txt', 'first');

        $this->hub->replaceVersion($this->owner, $doc, UploadedFile::fake()->createWithContent('plan.txt', 'second'));
        $doc->refresh();
        $this->assertSame(2, $doc->versions()->count());
        $this->assertSame('second', $this->actingAs($this->owner)->get(route('file-hub.download', $doc->id))->streamedContent());

        $first = $doc->versions()->where('version_number', 1)->firstOrFail();
        $this->hub->restoreVersion($this->owner, $doc, $first->id);
        $this->assertSame('first', $this->actingAs($this->owner)->get(route('file-hub.download', $doc->id))->streamedContent());
        $this->assertSame(3, $doc->versions()->count(), 'Restoring adds a new version; history is never rewritten.');
    }

    public function test_moving_into_a_wider_folder_keeps_access_when_asked(): void
    {
        $private = $this->folder('Private');
        $public = $this->folder('Public');
        $this->grant($public, ['streamer' => ['view' => true]]);
        $doc = $this->file($private, 'secret.txt');

        $this->assertTrue($this->hub->moveImpact($this->owner, $doc, $public->id)['broadens']);
        $this->hub->move($this->owner, $doc, $public->id, keepAccess: true);
        $this->assertFalse($this->sees($this->streamer, $doc->fresh()), 'Kept access must not open it to the new folder\'s roles.');

        $other = $this->file($private, 'plain.txt');
        $this->hub->move($this->owner, $other, $public->id, keepAccess: false);
        $this->assertTrue($this->sees($this->streamer, $other->fresh()));
    }

    public function test_a_folder_cannot_move_inside_itself_and_copies_need_upload_rights(): void
    {
        $parent = $this->folder('Parent');
        $child = $this->folder('Child', $parent);
        try {
            $this->hub->move($this->owner, $parent, $child->id);
            $this->fail('Expected the move to be refused.');
        } catch (FileHubException) {
            $this->addToAssertionCount(1);
        }

        $readOnly = $this->folder('Read only');
        $this->grant($readOnly, ['streamer' => ['view' => true, 'download' => true]]);
        $doc = $this->file($readOnly);
        $this->expectException(FileHubException::class);
        $this->hub->copy($this->streamer, $doc, $readOnly->id);
    }

    public function test_notifications_never_reach_people_who_cannot_open_the_file(): void
    {
        Notification::fake();
        $locked = $this->folder('Accounting');
        $this->grant($locked, ['accounting' => ['view' => true]]);
        $this->file($locked, 'tax.txt');

        Notification::assertNotSentTo([$this->streamer, $this->fulfillment, $this->admin], VortexAlert::class);
    }

    public function test_the_page_hides_restricted_documents_and_refuses_direct_ids(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true]]);
        $this->file($company, 'open-guide.txt');
        $secret = $this->file($company, 'secret-plan.txt');
        $this->grant($secret, ['admin' => ['view' => true]]);
        FileHubAccess::flush();

        Livewire::actingAs($this->streamer)->withQueryParams(['folder' => $company->id])->test(FileHub::class)
            ->assertSee('open-guide.txt')
            ->assertDontSee('secret-plan.txt')
            ->set('q', 'secret')
            ->assertDontSee('secret-plan.txt')
            ->call('openDocument', $secret->id)
            ->assertSet('doc', null)
            ->assertDontSee('secret-plan.txt');
    }
}
