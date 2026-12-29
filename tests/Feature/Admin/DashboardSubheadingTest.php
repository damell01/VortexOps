<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\DashboardImproved as Dashboard;
use App\Models\User;
use App\Models\WhatnotChannel;
use App\Support\AdminModules;
use App\Support\ChannelContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardSubheadingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AdminModules::flushMemo();
        $this->enableAdminModules();
        $this->withoutVite();
        config(['app.owner_email' => 'owner@vortex.com']);
        $this->actingAs(User::factory()->create(['email' => 'owner@vortex.com']));
    }

    public function test_subheading_shows_generic_brand_when_no_channel_selected(): void
    {
        ChannelContext::setActive(null);

        $dashboard = new Dashboard;
        $this->assertNull($dashboard->getSubheading(), 'The compact admin hero owns the channel context.');

        // The wording around it is marketing copy and has already been
        // rewritten once under this test. What has to hold is that the brand
        // is named when no channel is chosen.
        $this->assertSame('Vortex Breaks', $dashboard->getDashboardContextLabel());
        Livewire::test(Dashboard::class)->assertSeeHtml('<span data-vx-dashboard-context>Vortex Breaks</span>');
    }

    public function test_subheading_shows_the_active_channels_name(): void
    {
        $channel = WhatnotChannel::create(['name' => 'Vortex Collects', 'status' => 'active']);
        ChannelContext::setActive($channel->id);

        $dashboard = new Dashboard;
        $this->assertNull($dashboard->getSubheading(), 'The compact admin hero owns the channel context.');

        $this->assertSame('Vortex Collects', $dashboard->getDashboardContextLabel());
        Livewire::test(Dashboard::class)->assertSeeHtml('<span data-vx-dashboard-context>Vortex Collects</span>');
    }

    public function test_subheading_prefers_display_title_over_name_when_set(): void
    {
        $channel = WhatnotChannel::create(['name' => 'vb_main', 'display_title' => 'Vortex Breaks Main', 'status' => 'active']);
        ChannelContext::setActive($channel->id);

        $dashboard = new Dashboard;
        $this->assertNull($dashboard->getSubheading(), 'The compact admin hero owns the channel context.');

        // display_title wins over name — the point of the test, and the
        // part that would silently break.
        $this->assertSame('Vortex Breaks Main', $dashboard->getDashboardContextLabel());
        Livewire::test(Dashboard::class)
            ->assertSeeHtml('<span data-vx-dashboard-context>Vortex Breaks Main</span>')
            ->assertDontSeeHtml('<span data-vx-dashboard-context>vb_main</span>');
    }
}
