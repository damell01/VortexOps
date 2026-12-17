<?php

namespace Tests\Feature\FileHub;

use App\FileHub\FileHubAccess;
use App\FileHub\FileHubException;
use App\Models\FileHubFavorite;
use App\Models\FileHubRecentView;
use App\Models\FileHubShare;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Who can see and do what in File Hub, checked on the server. */
class FileHubAccessTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
    }

    public function test_a_new_top_level_folder_is_closed_to_everyone_but_owners(): void
    {
        $company = $this->folder('Company');
        $doc = $this->file($company);

        $this->assertTrue($this->sees($this->owner, $doc));
        $this->assertFalse($this->sees($this->admin, $doc));
        $this->assertFalse($this->sees($this->streamer, $doc));
    }

    public function test_view_download_upload_and_manage_stay_separate(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true], 'fulfillment' => ['view' => true, 'download' => true]]);

        $s = FileHubAccess::for($this->streamer)->folder($company);
        $this->assertTrue($s->view);
        $this->assertFalse($s->download);
        $this->assertFalse($s->upload);
        $this->assertFalse($s->manage);

        $f = FileHubAccess::for($this->fulfillment)->folder($company);
        $this->assertTrue($f->download);
        $this->assertFalse($f->upload);
    }

    public function test_subfolders_inherit_until_they_set_their_own_access(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true, 'download' => true]]);
        $policies = $this->folder('Policies', $company);
        $private = $this->folder('Private', $company);
        $this->grant($private, ['admin' => ['view' => true]]);
        $deep = $this->folder('Deep', $private);

        $this->assertTrue(FileHubAccess::for($this->streamer)->folder($policies)->view);
        $this->assertFalse(FileHubAccess::for($this->streamer)->folder($private)->view);
        $this->assertFalse(FileHubAccess::for($this->streamer)->folder($deep)->view, 'A folder under a restricted one must not reopen access.');
        $this->assertTrue(FileHubAccess::for($this->admin)->folder($deep)->view);
    }

    public function test_a_document_override_replaces_its_folders_access(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true], 'fulfillment' => ['view' => true]]);
        $open = $this->file($company, 'open.txt');
        $secret = $this->file($company, 'secret.txt');
        $this->grant($secret, ['fulfillment' => ['view' => true]]);

        $this->assertTrue($this->sees($this->streamer, $open));
        $this->assertFalse($this->sees($this->streamer, $secret));
        $this->assertTrue($this->sees($this->fulfillment, $secret));

        // A document can also open itself to a role its folder doesn't include.
        $locked = $this->folder('Locked');
        $handout = $this->file($locked, 'handout.txt');
        $this->grant($handout, ['streamer' => ['view' => true]]);
        $this->assertTrue($this->sees($this->streamer, $handout));
        $this->assertFalse(FileHubAccess::for($this->streamer)->folder($locked)->view);
    }

    public function test_the_uploader_keeps_control_of_their_own_document_but_cannot_widen_access(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true, 'upload' => true]]);
        $doc = $this->file($company, 'mine.txt', 'x', $this->streamer);

        $this->assertTrue(FileHubAccess::for($this->streamer)->document($doc)->manage);
        $this->assertFalse($this->hub->canChangeAccess($this->streamer, $doc));
        $this->expectException(FileHubException::class);
        $this->hub->setPermissions($this->streamer, $doc, false, [$this->roleId('fulfillment') => ['view' => true]]);
    }

    public function test_an_upload_only_subfolder_follows_its_parent(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true, 'upload' => true]]);
        FileHubAccess::flush();
        $sub = $this->hub->createFolder($this->streamer, $company->id, 'Streamer notes');

        $this->assertNull($sub->owner_id, 'Someone who can only upload must not own (and so manage) a new subfolder.');
        $this->assertTrue((bool) $sub->inherits_permissions);
    }

    public function test_restricted_documents_never_show_in_search_favorites_recent_or_shared(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true]]);
        $doc = $this->file($company, 'payroll-summary.txt', 'x', null, ['payroll']);

        // The streamer favorites it, opens it and is sent it, then loses access.
        $this->hub->toggleFavorite($this->streamer, $doc);
        $this->hub->recordView($this->streamer, $doc);
        FileHubAccess::flush();
        $this->hub->share($this->owner, $doc, [$this->streamer->id]);
        $this->assertSame(1, FileHubShare::count());
        $this->grant($doc, ['admin' => ['view' => true]]);

        $visible = FileHubAccess::for($this->streamer)->documentQuery(true);
        $this->assertFalse((clone $visible)->where('name', 'like', '%payroll%')->exists());
        $this->assertFalse((clone $visible)->whereIn('id', FileHubFavorite::where('user_id', $this->streamer->id)->pluck('document_id'))->exists());
        $this->assertFalse((clone $visible)->whereIn('id', FileHubRecentView::where('user_id', $this->streamer->id)->pluck('document_id'))->exists());
        $this->assertFalse((clone $visible)->whereIn('id', FileHubShare::where('shared_with', $this->streamer->id)->pluck('document_id'))->exists());
    }

    public function test_sharing_never_grants_access(): void
    {
        $locked = $this->folder('Accounting');
        $doc = $this->file($locked, 'tax.txt');

        $result = $this->hub->share($this->owner, $doc, [$this->streamer->id]);

        $this->assertSame([], $result['shared']);
        $this->assertSame([$this->streamer->name], $result['skipped']);
        $this->assertFalse($this->sees($this->streamer, $doc));
    }

    public function test_archived_items_keep_their_restrictions(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true]]);
        $secret = $this->file($company, 'secret.txt');
        $this->grant($secret, ['admin' => ['view' => true]]);
        $this->hub->archive($this->owner, $secret);
        FileHubAccess::flush();

        $this->assertFalse($this->sees($this->owner, $secret), 'Archived documents leave the normal lists.');
        $this->assertTrue(FileHubAccess::for($this->owner)->documentQuery(true)->whereKey($secret->id)->exists());
        $this->assertFalse(FileHubAccess::for($this->streamer)->documentQuery(true)->whereKey($secret->id)->exists());

        $this->hub->restore($this->owner, $secret->fresh());
        $this->assertFalse($this->sees($this->streamer, $secret), 'Restoring keeps the restriction.');
        $this->assertTrue($this->sees($this->admin, $secret));
    }

    public function test_lookups_by_id_say_not_found_when_access_is_missing(): void
    {
        $locked = $this->folder('Accounting');
        $doc = $this->file($locked);

        try {
            $this->hub->findDocument($this->streamer, $doc->id);
            $this->fail('Expected a not-found error.');
        } catch (FileHubException $e) {
            $this->assertStringContainsString('doesn\'t exist', $e->getMessage());
        }
        $this->expectException(FileHubException::class);
        $this->hub->findFolder($this->streamer, $locked->id);
    }

    public function test_only_admins_create_top_level_folders(): void
    {
        $this->assertTrue(FileHubAccess::for($this->admin)->canCreateRootFolders());
        $this->expectException(FileHubException::class);
        $this->hub->createFolder($this->streamer, null, 'Mine');
    }

    public function test_suggested_folders_keep_accounting_closed_to_other_roles(): void
    {
        $this->hub->createSuggestedFolders($this->owner);
        FileHubAccess::flush();
        $accounting = \App\Models\FileHubFolder::whereNull('parent_id')->where('name', 'Accounting')->firstOrFail();

        $this->assertFalse(FileHubAccess::for($this->streamer)->folder($accounting)->view);
        $this->assertFalse(FileHubAccess::for($this->fulfillment)->folder($accounting)->view);
        $this->assertTrue(FileHubAccess::for($this->accounting)->folder($accounting)->view);
    }
}
