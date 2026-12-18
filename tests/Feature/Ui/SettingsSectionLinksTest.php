<?php

namespace Tests\Feature\Ui;

use App\Filament\Pages\AppSettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The Settings sidebar links every section on the page, and nothing that isn't there. */
class SettingsSectionLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.owner_email' => 'owner@example.test']);
        $this->enableAdminModules();
        Role::findOrCreate('admin', 'web');
    }

    /** @return array{0:list<string>,1:string} sidebar targets, the page */
    private function settingsFor(User $user): array
    {
        $this->actingAs($user);
        $html = $this->get(AppSettings::getUrl(panel: 'admin'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<nav aria-label="Settings sections".*?</nav>#s', $html, $nav));
        preg_match_all('#href="\#([^"]+)"#', $nav[0], $m);

        return [$m[1], $html];
    }

    public function test_every_section_is_linked_for_the_owner(): void
    {
        [$links, $html] = $this->settingsFor(User::factory()->create(['email' => 'owner@example.test']));

        // Every section heading on the page has a link, and every link a section.
        preg_match_all('#<h2 class="text-sm font-(?:bold|semibold)[^"]*">#', $html, $headings);
        $this->assertGreaterThanOrEqual(17, count($links));
        // Notifications is a link card to its own page, with no h2 of its own.
        $this->assertCount(count($headings[0]) + 1, $links, 'one link per section');
        $this->assertContains('notifications', $links);
        foreach ($links as $id) {
            $this->assertMatchesRegularExpression('#\sid="'.preg_quote($id, '#').'"#', $html, "#{$id} exists");
        }
        $this->assertSame(count($links), count(array_unique($links)));
    }

    public function test_admins_get_links_only_to_the_sections_they_see(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        [$links, $html] = $this->settingsFor($admin->fresh());

        foreach ($links as $id) {
            $this->assertMatchesRegularExpression('#\sid="'.preg_quote($id, '#').'"#', $html, "#{$id} exists");
        }
        foreach (['branding', 'payroll', 'operations', 'show-workflow', 'vortex-fee'] as $id) {
            $this->assertContains($id, $links);
        }
        foreach (['modules', 'system', 'database-backup', 'inventory-repurchase'] as $id) {
            $this->assertNotContains($id, $links, "{$id} is the owner's");
        }
    }

    public function test_the_help_line_names_no_one_and_points_at_the_save_button(): void
    {
        [, $html] = $this->settingsFor(User::factory()->create(['email' => 'owner@example.test']));
        $this->assertStringContainsString('Save changes at the bottom of the page', $html);
        $this->assertStringNotContainsString('Save Changes at the top', $html);
        $this->assertStringNotContainsString('Ty and Luna', $html);
    }
}
