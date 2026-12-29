<?php

namespace Tests\Feature\FileHub;

use App\Filament\Pages\FileHub;
use App\FileHub\FileHubAccess;
use App\Models\FileHubDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Access dialog: roles on the left with everyone in each, people with
 * checkboxes and a level each, Select all, a whole-role level, and one Save
 * for all of it. The server still decides: anything it wouldn't take is
 * dropped or refused, whatever the dialog sends.
 */
class FileHubSharePickerTest extends TestCase
{
    use FileHubTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFileHub();
        $this->enableAdminModules([...\App\Support\AdminModules::enabledSlugs(), 'files']);
    }

    private function rootFile(string $name): FileHubDocument
    {
        $doc = $this->hub->upload($this->admin, null, UploadedFile::fake()->createWithContent($name, 'hello'));
        FileHubAccess::flush();

        return $doc;
    }

    public function test_everyone_grants_view_only_to_current_and_future_role_members_and_can_be_revoked(): void
    {
        $doc = $this->rootFile('company-guide.txt');
        $key = 'd:'.$doc->id;
        $page = Livewire::actingAs($this->admin)->test(FileHub::class)
            ->call('startAccess', $key)->assertSee('Everyone')
            ->call('setPickMode', 'everyone')->call('saveAccess')->assertHasNoErrors();

        $new = $this->person('new-member@example.test', 'streamer');
        FileHubAccess::flush();
        foreach ([$new, $this->fulfillment, $this->streamer] as $person) {
            $permissions = FileHubAccess::for($person)->document($doc->fresh());
            $this->assertTrue($permissions->view);
            $this->assertFalse($permissions->download);
            $this->assertFalse($permissions->manage);
        }
        $page->call('startAccess', $key)->assertSet('pickMode', 'everyone')
            ->call('setPickMode', 'admins')->call('saveAccess')->assertHasNoErrors();
        FileHubAccess::flush();
        $this->assertFalse($this->sees($new, $doc->fresh()));
    }

    public function test_each_role_lists_everyone_in_it_with_a_checkbox_and_a_level(): void
    {
        $second = $this->person('packer2@example.test', 'fulfillment');
        $doc = $this->rootFile('packing-guide.txt');

        $html = Livewire::actingAs($this->admin)->test(FileHub::class)
            ->call('startAccess', 'd:'.$doc->id)
            ->call('setPickMode', 'custom')
            ->assertSee('Roles')
            ->assertSee('Everyone')
            ->assertSee('Select all')
            ->assertSee('Whole role access')
            ->assertSee('Set selected to')
            ->assertSee('Save access')
            ->html();

        $data = $this->pickerData($html);
        $fulfillment = (string) $this->roleId('fulfillment');

        // The role shows its head count, and both of its people carry the role, so opening it lists them.
        $this->assertSame('Fulfillment', $data['roleInfo'][$fulfillment]['label']);
        $this->assertSame(2, $data['roleInfo'][$fulfillment]['count']);
        foreach ([$this->fulfillment, $second] as $person) {
            $this->assertContains($fulfillment, $data['people'][$person->id]['roles']);
            $this->assertStringContainsString('aria-label="Give '.e($person->name).' individual access"', $html);
            $this->assertStringContainsString('aria-label="Individual access for '.e($person->name).'"', $html);
        }
        $this->assertNotContains($fulfillment, $data['people'][$this->streamer->id]['roles']);

        // Each person appears once, whichever role is open.
        $this->assertSame(1, substr_count($html, 'wire:key="pu-'.$this->fulfillment->id.'"'));
        // Roles and people are held in the browser and sent together on Save, not one request per click.
        $this->assertStringContainsString("\$wire.entangle('pickUsers')", $html);
        $this->assertStringContainsString("\$wire.entangle('pickRoles')", $html);
        $this->assertStringNotContainsString('wire:model.live="pickRoles', $html);
    }

    public function test_a_whole_role_and_several_people_save_together(): void
    {
        $second = $this->person('packer2@example.test', 'fulfillment');
        $doc = $this->rootFile('packing-guide.txt');
        $key = 'd:'.$doc->id;

        Livewire::actingAs($this->admin)->test(FileHub::class)
            ->call('startAccess', $key)
            ->call('setPickMode', 'custom')
            ->set('pickRoles.'.$this->roleId('streamer'), 'view')
            ->set('pickUsers', [(string) $this->fulfillment->id => 'download', (string) $second->id => 'manage'])
            ->call('saveAccess')
            ->assertHasNoErrors()
            ->assertSet('modal', null);

        FileHubAccess::flush();
        $doc = $doc->fresh();
        $this->assertTrue($this->sees($this->streamer, $doc));
        $this->assertFalse(FileHubAccess::for($this->streamer)->document($doc)->download);
        $this->assertTrue(FileHubAccess::for($this->fulfillment)->document($doc)->download);
        $this->assertFalse(FileHubAccess::for($this->fulfillment)->document($doc)->manage);
        $this->assertTrue(FileHubAccess::for($second)->document($doc)->manage);
        $this->assertFalse($this->sees($this->accounting, $doc));
    }

    public function test_the_server_drops_people_and_levels_the_dialog_could_not_offer(): void
    {
        $doc = $this->rootFile('payroll.txt');
        $roleless = User::factory()->create(['email' => 'norole@example.test', 'must_change_password' => false]);

        Livewire::actingAs($this->admin)->test(FileHub::class)
            ->call('startAccess', 'd:'.$doc->id)
            ->call('setPickMode', 'custom')
            ->set('pickUsers', [$this->streamer->id => 'view', $roleless->id => 'manage', $this->accounting->id => 'owner'])
            ->call('saveAccess')
            ->assertSet('modal', null);

        FileHubAccess::flush();
        $doc = $doc->fresh();
        $this->assertTrue($this->sees($this->streamer, $doc));
        $this->assertFalse(FileHubAccess::for($this->streamer)->document($doc)->download);
        $this->assertFalse($this->sees($roleless, $doc));
        $this->assertFalse($this->sees($this->accounting, $doc));
    }

    public function test_someone_who_cannot_change_access_cannot_save_it_by_sending_the_form(): void
    {
        $company = $this->folder('Company');
        $this->grant($company, ['streamer' => ['view' => true, 'download' => true]]);
        $doc = $this->file($company, 'roster.txt');

        Livewire::actingAs($this->streamer)->test(FileHub::class)
            ->call('startAccess', 'd:'.$doc->id)
            ->assertSet('modal', null)
            // Forcing the dialog's state and saving anyway changes nothing.
            ->set('modalTargets', ['d:'.$doc->id])
            ->set('pickMode', 'custom')
            ->set('pickUsers', [$this->fulfillment->id => 'manage'])
            ->call('saveAccess');

        FileHubAccess::flush();
        $this->assertFalse($this->sees($this->fulfillment, $doc->fresh()));
        $this->assertFalse(FileHubAccess::for($this->streamer)->document($doc->fresh())->manage);
    }

    /** @return array{roleInfo: array<string, array{label: string, count: int}>, people: array<string, array{name: string, roles: list<string>, search: string}>} */
    private function pickerData(string $html): array
    {
        $out = [];
        foreach (['roleInfo', 'people'] as $name) {
            $this->assertMatchesRegularExpression("/{$name}: JSON\\.parse\\('(.*?)'\\)/s", $html);
            preg_match("/{$name}: JSON\\.parse\\('(.*?)'\\)/s", $html, $m);
            $json = json_decode('"'.str_replace('"', '\\"', html_entity_decode($m[1])).'"');
            $out[$name] = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        }

        return $out;
    }
}
