<?php

namespace Tests\Feature\FileHub;

use App\FileHub\FileHubAccess;
use App\FileHub\FileHubException;
use App\Models\FileHubDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Drive-style File Hub: documents at the top level with no folder, and
 * choosing who can see something (roles and named people) when adding it.
 * Every check here runs on the server.
 */
class FileHubDriveTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
    }

    private function rootFile(?array $choice = null, string $name = 'plan.txt', $as = null): FileHubDocument
    {
        $doc = $this->hub->upload($as ?? $this->admin, null, UploadedFile::fake()->createWithContent($name, 'hello'), choice: $choice);
        FileHubAccess::flush();

        return $doc;
    }

    public function test_a_top_level_document_defaults_to_admins_only(): void
    {
        $doc = $this->rootFile();

        $this->assertNull($doc->folder_id);
        $this->assertFalse((bool) $doc->inherits_permissions);
        $this->assertTrue($this->sees($this->admin, $doc));
        $this->assertTrue($this->sees($this->owner, $doc));
        $this->assertFalse($this->sees($this->streamer, $doc));
        $this->assertFalse($this->sees($this->accounting, $doc));
        $this->assertFalse(FileHubAccess::for($this->fulfillment)->document($doc)->view);
    }

    public function test_choosing_roles_when_adding_a_top_level_document(): void
    {
        $doc = $this->rootFile(['mode' => 'custom', 'roles' => [$this->roleId('streamer') => 'view']]);

        $this->assertTrue($this->sees($this->streamer, $doc));
        $abilities = FileHubAccess::for($this->streamer)->document($doc);
        $this->assertTrue($abilities->view);
        $this->assertFalse($abilities->download);
        $this->assertFalse($this->sees($this->fulfillment, $doc));
        // Admins were not picked, so the Admin role doesn't get in; the person who added it still does.
        $this->assertFalse($this->sees($this->person('other-admin@example.test', 'admin'), $doc));
        $this->assertTrue($this->sees($this->admin, $doc));
    }

    public function test_choosing_a_person_when_adding_a_document(): void
    {
        $doc = $this->rootFile(['mode' => 'custom', 'users' => [$this->fulfillment->id => 'download']]);

        $this->assertTrue($this->sees($this->fulfillment, $doc));
        $this->assertTrue(FileHubAccess::for($this->fulfillment)->document($doc)->download);
        $this->assertFalse(FileHubAccess::for($this->fulfillment)->document($doc)->manage);

        $otherPacker = $this->person('packer2@example.test', 'fulfillment');
        $this->assertFalse($this->sees($otherPacker, $doc));
        $this->assertFalse($this->sees($this->streamer, $doc));
    }

    public function test_only_admins_can_add_at_the_top_level(): void
    {
        $this->expectException(FileHubException::class);
        $this->rootFile(as: $this->streamer);
    }

    public function test_someone_who_can_only_upload_cannot_choose_access_in_a_folder(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true, 'upload' => true]]);

        // Following the folder is fine.
        $doc = $this->hub->upload($this->streamer, $company->id, UploadedFile::fake()->createWithContent('a.txt', 'x'), choice: ['mode' => 'inherit']);
        $this->assertTrue((bool) $doc->inherits_permissions);

        try {
            $this->hub->upload($this->streamer, $company->id, UploadedFile::fake()->createWithContent('b.txt', 'x'), choice: ['mode' => 'custom', 'users' => [$this->streamer->id => 'view']]);
            $this->fail('An uploader without Manage chose who can see a file.');
        } catch (FileHubException) {
            $this->assertSame(1, FileHubDocument::count());
        }
    }

    public function test_a_folder_manager_can_narrow_who_sees_a_new_file(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true, 'download' => true], 'accounting' => ['view' => true]]);

        $doc = $this->hub->upload($this->owner, $company->id, UploadedFile::fake()->createWithContent('pay.txt', 'x'), choice: ['mode' => 'custom', 'roles' => [$this->roleId('accounting') => 'download']]);
        FileHubAccess::flush();

        $this->assertFalse((bool) $doc->inherits_permissions);
        $this->assertTrue($this->sees($this->accounting, $doc));
        $this->assertFalse($this->sees($this->streamer, $doc));
    }

    public function test_choosing_who_sees_a_new_folder(): void
    {
        $folder = $this->hub->createFolder($this->admin, null, 'Packing', choice: ['mode' => 'custom', 'roles' => [$this->roleId('fulfillment') => 'download'], 'users' => [$this->streamer->id => 'view']]);
        FileHubAccess::flush();

        $this->assertTrue(FileHubAccess::for($this->fulfillment)->folder($folder)->download);
        $this->assertTrue(FileHubAccess::for($this->streamer)->folder($folder)->view);
        $this->assertFalse(FileHubAccess::for($this->streamer)->folder($folder)->download);
        $this->assertFalse(FileHubAccess::for($this->accounting)->folder($folder)->view);

        // A document added later follows the folder, people included.
        $doc = $this->file($folder);
        $this->assertTrue($this->sees($this->streamer, $doc));
        $this->assertFalse($this->sees($this->accounting, $doc));
    }

    public function test_a_person_row_on_a_folder_is_saved_with_the_access_editor(): void
    {
        $company = $this->folder('Company');
        $doc = $this->file($company);
        $this->hub->setPermissions($this->owner, $company, false, [], [$this->accounting->id => ['view' => true, 'download' => true]]);
        FileHubAccess::flush();

        $this->assertTrue($this->sees($this->accounting, $doc));
        $this->assertFalse($this->sees($this->streamer, $doc));
        $this->assertSame([$this->accounting->id], array_keys($this->hub->permissionMatrix($this->owner, $company)['users']));
    }

    public function test_moving_to_the_top_level_keeps_who_can_see_it(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true]]);
        $doc = $this->file($company);

        $this->hub->move($this->owner, $doc, null);
        FileHubAccess::flush();
        $doc->refresh();

        $this->assertNull($doc->folder_id);
        $this->assertTrue($this->sees($this->streamer, $doc));
        $this->assertFalse($this->sees($this->fulfillment, $doc));

        $this->expectException(FileHubException::class);
        $this->hub->move($this->streamer, $this->file($company, 'other.txt'), null);
    }

    public function test_an_archived_folder_does_not_hide_top_level_documents(): void
    {
        $old = $this->folder('Old');
        $this->hub->archive($this->owner, $old);
        $doc = $this->rootFile(['mode' => 'custom', 'roles' => [$this->roleId('streamer') => 'view']]);

        $this->assertTrue($this->sees($this->streamer, $doc));
        $this->assertTrue($this->sees($this->owner, $doc));
    }

    public function test_upload_route_takes_the_top_level_and_an_access_choice(): void
    {
        $this->enableAdminModules([...\App\Support\AdminModules::enabledSlugs(), 'files']);

        $this->actingAs($this->admin)->postJson(route('file-hub.upload'), [
            'file' => UploadedFile::fake()->createWithContent('menu.txt', 'x'),
            'access' => ['mode' => 'custom', 'roles' => [$this->roleId('fulfillment') => 'download']],
        ])->assertOk();

        $doc = FileHubDocument::firstOrFail();
        $this->assertNull($doc->folder_id);
        $this->assertTrue($this->sees($this->fulfillment, $doc));
        $this->assertFalse($this->sees($this->streamer, $doc));

        $this->actingAs($this->streamer)->postJson(route('file-hub.upload'), [
            'file' => UploadedFile::fake()->createWithContent('mine.txt', 'x'),
        ])->assertStatus(422);
        $this->assertSame(1, FileHubDocument::count());
    }

    public function test_batched_document_abilities_match_individual_checks(): void
    {
        $documents = collect([
            $this->rootFile(['mode' => 'custom', 'roles' => [$this->roleId('streamer') => 'view']], 'role.txt'),
            $this->rootFile(['mode' => 'custom', 'users' => [$this->streamer->id => 'download']], 'personal.txt'),
            $this->rootFile(name: 'hidden.txt'),
        ]);
        $direct = FileHubAccess::for($this->streamer);
        $expected = $documents->map(fn ($doc) => $direct->document($doc))->all();
        FileHubAccess::flush();

        $batched = FileHubAccess::for($this->streamer);
        $batched->primeDocumentAbilities($documents);
        $this->assertEquals($expected, $documents->map(fn ($doc) => $batched->document($doc))->all());
        $this->assertTrue($batched->document($documents[0])->view);
        $this->assertFalse($batched->document($documents[0])->download);
        $this->assertTrue($batched->document($documents[1])->download);
        $this->assertFalse($batched->document($documents[2])->view);
    }

}
