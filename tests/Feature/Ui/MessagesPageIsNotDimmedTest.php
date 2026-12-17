<?php

namespace Tests\Feature\Ui;

use App\Filament\Pages\Messages;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Messages page opens the chat in its full-screen layout (list and thread
 * side by side). That layout, built for the floating widget, draws a 100vmax
 * box-shadow round the card to dim the rest of the screen and lifts the card
 * above everything. On the page that greyed out the whole page, top nav bar
 * included, so the nav links looked disabled. The page must override both, and
 * the phone rules that pin the floating chat to the screen and lock page
 * scrolling must leave the page alone.
 */
class MessagesPageIsNotDimmedTest extends TestCase
{
    use RefreshDatabase;

    private function css(): string
    {
        return file_get_contents(resource_path('css/communications.css'));
    }

    /** @return array<int, string> declaration blocks whose selector mentions every needle */
    private function rulesFor(string ...$needles): array
    {
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $this->css(), $m, PREG_SET_ORDER);

        $blocks = [];
        foreach ($m as [, $selector, $body]) {
            $hit = true;
            foreach ($needles as $needle) {
                $hit = $hit && str_contains($selector, $needle);
            }
            if ($hit) {
                $blocks[] = $body;
            }
        }

        return $blocks;
    }

    public function test_page_card_has_no_screen_dimming_shadow_or_top_layer_z_index(): void
    {
        $rules = $this->rulesFor('.vx-messages-page', '.vx-chatify-page-shell', '.vx-chatify-drawer', '.is-full');
        $this->assertNotEmpty($rules, 'The Messages page needs its own rule for the full-screen drawer.');

        $body = implode(';', $rules);
        $this->assertMatchesRegularExpression('/box-shadow:[^;]*!important/', $body);
        $this->assertStringNotContainsString('100vmax', $body);
        $this->assertMatchesRegularExpression('/z-index:auto!important/', $body);
        $this->assertMatchesRegularExpression('/position:relative!important/', $body);
    }

    public function test_floating_phone_rules_skip_the_page(): void
    {
        $css = $this->css();

        $this->assertStringContainsString('html:has(.vx-chatify-shell.is-open:not(.vx-chatify-page-shell))', $css);
        $this->assertStringNotContainsString('html:has(.vx-chatify-shell.is-open)', $css);
        $this->assertStringContainsString('.vx-chatify-shell:not(.vx-chatify-page-shell) .vx-chatify-drawer.vx-chatify-native{inset:0!important', $css);
        $this->assertStringContainsString('.vx-chatify-shell.is-open:not(.vx-chatify-page-shell) .vx-chatify-drawer.vx-chatify-native,', $css);
    }

    public function test_messages_page_renders_the_chat_as_a_page_panel(): void
    {
        config(['chatify-preview.available' => true, 'chatify-preview.enabled' => false, 'chatify-preview.team_enabled' => true]);
        $worker = User::factory()->create();
        $worker->assignRole(Role::findOrCreate('fulfillment', 'web'));

        $html = $this->actingAs($worker)->get(Messages::getUrl(panel: 'admin'))->assertOk()->getContent();

        $this->assertStringContainsString('vx-messages-page', $html);
        $this->assertStringContainsString('vx-chatify-shell vx-chatify-page-shell', $html);
        $this->assertStringContainsString('vortexChatifyWidget(true)', $html);
        // The compose backdrop stays hidden until someone starts a new message.
        $this->assertMatchesRegularExpression('/<div class="vx-chatify-compose-backdrop" x-show="showNew" x-cloak/', $html);
        // Only one chat on the page: the floating widget is not added on top.
        $this->assertSame(1, substr_count($html, 'id="vx-chatify-drawer"'));
    }
}
