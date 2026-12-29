<?php

namespace Tests\Feature\Shows;

use App\Filament\Pages\Shows;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WhatnotChannel;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Shows Overview is a scheduling calendar: Month by default, a day never grows
 * past three entries, "+N more" and the date number open that day, an empty
 * day opens Add Show with the date chosen, and every view reads one data set.
 */
class ShowsCalendarTest extends TestCase
{
    use RefreshDatabase;

    private WhatnotChannel $channel;

    private Streamer $jess;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 15:00:00');
        $this->enableAdminModules();
        $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));

        $this->channel = WhatnotChannel::create(['name' => 'Vortex Cards', 'whatnot_username' => 'vortexcards', 'status' => 'active']);
        $this->jess = Streamer::create(['whatnot_channel_id' => $this->channel->id, 'name' => 'Jess', 'email' => 'jess@example.com', 'payout_type' => 'profit_share', 'payout_percentage' => 20, 'status' => 'active', 'user_id' => \App\Models\User::factory()->create()->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function show(string $date, ?string $start, ?string $end = null, string $title = 'Show'): Show
    {
        return Show::create([
            'whatnot_channel_id' => $this->channel->id,
            'title' => $title,
            'show_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'status' => 'draft',
        ]);
    }

    public function test_list_has_all_rows_and_search_includes_streamers(): void
    {
        foreach (range(1, 6) as $hour) {
            $show = $this->show('2026-10-07', "0{$hour}:00:00", title: "Break {$hour}");
        }
        $show->streamers()->attach($this->jess->id, ['is_primary' => true]);

        Livewire::test(Shows::class)->call('setView', 'list')
            ->assertSee('Shows on October 7, 2026')->assertSee('Report')->assertSee('View Break 6')
            ->set('searchQuery', 'Jess')->assertSee('Break 6')->assertDontSee('Break 1');
    }

    public function test_it_opens_on_the_current_month(): void
    {
        $this->show('2026-10-07', '14:00', '16:30', 'Vortex Cards Night')->streamers()->attach($this->jess->id);

        Livewire::test(Shows::class)
            ->assertOk()
            ->assertSet('viewMode', 'cards')
            ->assertSet('anchor', '2026-10-07')
            ->assertSee('October 2026')
            ->assertSee('Vortex Cards Night');
    }

    public function test_overview_renders_two_reviewed_reports_under_strict_loading(): void
    {
        $this->jess->update(['payout_type' => 'pwe_labels']);
        foreach ([
            'Awaiting packing review' => null,
            'Packing review finished' => now()->subHours(2),
        ] as $title => $fulfillmentReviewedAt) {
            $show = $this->show('2026-10-06', '14:00', '16:00', $title);
            $show->streamers()->attach($this->jess->id);
            StreamerLogEntry::withoutEvents(fn () => StreamerLogEntry::create([
                'show_id' => $show->id,
                'streamer_id' => $this->jess->id,
                'status' => 'admin_approved',
                'submitted_at' => now()->subHours(4),
                'reviewed_at' => now()->subHours(3),
                'fulfillment_reviewed_at' => $fulfillmentReviewedAt,
            ]));
        }

        $this->withoutExceptionHandling()->get('/admin/shows-overview?date=2026-10-06')
            ->assertOk()->assertSee('Awaiting packing review')->assertSee('Packing review finished');

        $rows = Livewire::test(Shows::class)->instance()->presented->pluck('workflow', 'title');
        $this->assertSame('Fulfillment review', $rows['Awaiting packing review']);
        $this->assertSame('Completed', $rows['Packing review finished']);
    }

    public function test_a_busy_day_shows_three_and_how_many_more_the_day_panel_lists_the_rest(): void
    {
        foreach (['14:00', '16:30', '18:00', '20:30', '22:30', '23:30'] as $i => $t) $this->show('2026-10-07', $t, null, "Slot {$i}");

        // The cell shows the first three and "+3 more"; every show is still in
        // the page's data, which the day panel lists when the day is picked.
        $page = Livewire::test(Shows::class)->call('setView', 'month')
            ->assertSeeHtml('title="Slot 0 · ')
            ->assertSeeHtml('title="Slot 2 · ')
            ->assertDontSeeHtml('title="Slot 3 · ')
            ->assertSee('+3 more')
            ->assertSeeHtml('class="vx-dayp"');
        $this->assertCount(6, collect($page->instance()->calendarPayload()['shows'])->where('date', '2026-10-07'));
    }

    public function test_a_day_of_three_shows_them_all(): void
    {
        foreach (['14:00', '16:30', '18:00'] as $i => $t) $this->show('2026-10-08', $t, null, "Thursday {$i}");

        Livewire::test(Shows::class)->call('setView', 'month')
            ->assertSeeHtml('title="Thursday 0 · ')->assertSeeHtml('title="Thursday 1 · ')->assertSeeHtml('title="Thursday 2 · ')
            ->assertDontSee('more</button>', false);
    }

    public function test_more_and_the_date_number_open_the_day_view(): void
    {
        foreach (['14:00', '16:30', '18:00', '20:30'] as $i => $t) $this->show('2026-10-07', $t, null, "Slot {$i}");

        Livewire::test(Shows::class)
            ->call('openDay', '2026-10-07')
            ->assertSet('viewMode', 'day')
            ->assertSet('anchor', '2026-10-07')
            ->assertSee('Wednesday, October 7, 2026')
            ->assertSee('Slot 3');
    }

    public function test_an_empty_day_opens_add_show_with_that_date(): void
    {
        Livewire::test(Shows::class)
            ->mountAction('addShow', ['date' => '2026-10-15', 'time' => '19:30'])
            ->assertSchemaStateSet(['show_date' => '2026-10-15', 'start_time' => '19:30'])
            ->set('mountedActions.0.data.title', 'Mid-month Break')
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $show = Show::firstWhere('title', 'Mid-month Break');
        $this->assertNotNull($show);
        $this->assertSame('2026-10-15', $show->show_date->toDateString());
        $this->assertSame('manual', $show->import_source);
    }

    public function test_navigation_moves_by_the_active_view(): void
    {
        Livewire::test(Shows::class)
            ->call('goNext')->assertSet('anchor', '2026-11-07')
            ->call('setView', 'week')->call('goPrevious')->assertSet('anchor', '2026-10-31')
            ->call('setView', 'day')->call('goNext')->assertSet('anchor', '2026-11-01')
            ->call('goToToday')->assertSet('anchor', '2026-10-07');
    }

    public function test_a_day_lists_its_shows_in_the_order_they_start(): void
    {
        // A midnight start is the start of its calendar day, as Whatnot dates it.
        $this->show('2026-10-07', '00:00', '01:30', 'Late Night');
        $this->show('2026-10-07', '22:30', '23:59', 'Ten Thirty');
        $this->show('2026-10-07', '14:00', '16:30', 'Afternoon');

        $titles = Livewire::test(Shows::class)->instance()->dayShows()->pluck('title')->all();

        $this->assertSame(['Late Night', 'Afternoon', 'Ten Thirty'], $titles);
    }

    public function test_live_upcoming_and_completed_states(): void
    {
        $this->show('2026-10-07', '14:00', '16:30', 'On Air');
        $this->show('2026-10-07', '18:00', '19:30', 'Tonight');
        $this->show('2026-10-06', '18:00', '19:30', 'Yesterday');

        $states = Livewire::test(Shows::class)->instance()->presented->pluck('state', 'title')->all();

        $this->assertSame(['Yesterday' => 'done', 'On Air' => 'live', 'Tonight' => 'upcoming'], $states);
    }

    public function test_week_view_places_overlapping_shows_in_lanes(): void
    {
        $this->show('2026-10-07', '18:00', '20:00', 'A');
        $this->show('2026-10-07', '19:00', '21:00', 'B');

        $page = Livewire::test(Shows::class)->call('setView', 'week')->assertOk()->instance();
        $wed = $page->weekGrid()['columns'][3]['timed']->keyBy('title');

        $this->assertSame(0, $wed['A']['lane']);
        $this->assertSame(1, $wed['B']['lane']);
        $this->assertSame(2, $wed['B']['lanes']);
    }

    public function test_a_show_that_overlaps_nothing_keeps_the_full_week_column(): void
    {
        $this->show('2026-10-07', '14:00', '15:00', 'Solo');
        $this->show('2026-10-07', '18:00', '20:00', 'A');
        $this->show('2026-10-07', '19:00', '21:00', 'B');

        $wed = Livewire::test(Shows::class)->instance()->weekGrid()['columns'][3]['timed']->keyBy('title');

        $this->assertSame(1, $wed['Solo']['lanes']);
        $this->assertSame(2, $wed['A']['lanes']);
    }

    public function test_list_view_shows_every_show_on_selected_day_and_keeps_month_totals(): void
    {
        $this->show('2026-10-07', '14:00', null, 'Wednesday Show');
        $this->show('2026-10-08', '17:00', null, 'Thursday Show');
        $this->show('2026-11-02', '17:00', null, 'November Show');

        foreach (range(1, 5) as $i) $this->show('2026-10-07', '15:00', null, "Extra show {$i}");
        $page = Livewire::test(Shows::class)->call('setView', 'list')
            ->assertSeeHtml('aria-label="View Wednesday Show"')
            ->assertSeeHtml('aria-label="View Extra show 5"')
            ->assertDontSeeHtml('aria-label="View Thursday Show"');
        $month = $page->instance()->monthStats;
        $this->assertSame(7, $month['total']);
        $this->assertCount(6, $page->instance()->calendarPayload()['shows']);
        $this->assertSame([6, 1], $page->instance()->dateCarousel()->slice(6, 2)->pluck('count')->all());
        $page->call('goToDate', '2026-10-08')
            ->assertSeeHtml('aria-label="View Thursday Show"')
            ->assertDontSeeHtml('aria-label="View Wednesday Show"');
        $this->assertSame($month, $page->instance()->monthStats);
        $page->call('goToDate', '2026-11-02');
        $this->assertSame(1, $page->instance()->monthStats['total']);
    }

    public function test_cards_view_shows_each_show_with_its_cover(): void
    {
        $show = $this->show('2026-10-07', '14:00', null, 'Covered Show');
        $show->forceFill(['cover_image_url' => '/storage/show-covers/1-abc.webp'])->saveQuietly();
        $this->show('2026-10-08', '17:00', null, 'Plain Show');
        $this->show('2026-11-02', '17:00', null, 'November Show');

        Livewire::test(Shows::class)
            ->assertSee('Wednesday, Oct 7')->assertSeeHtml('title="Covered Show"')->assertSee('/storage/show-covers/1-abc.webp', false)
            ->assertDontSeeHtml('title="Plain Show"')->call('goToDate', '2026-10-08')
            ->assertSeeHtml('title="Plain Show"')->assertDontSeeHtml('title="Covered Show"');
    }

    public function test_the_drawer_payload_carries_the_show_summary(): void
    {
        $show = $this->show('2026-10-07', '14:00', '16:30', 'Vortex Cards');
        $show->update(['gross_revenue' => 8920, 'whatnot_net' => 6340, 'units_sold' => 186, 'total_views' => 342]);
        $show->streamers()->attach($this->jess->id);

        $p = Livewire::test(Shows::class)->instance()->calendarPayload()['shows'][$show->id];

        $this->assertSame('Vortex Cards', $p['channel']);
        $this->assertSame('Jess', $p['streamers']);
        $this->assertSame('$8,920', $p['gross']);
        $this->assertSame('186', $p['units']);
        $this->assertSame('2h 30m', $p['duration']);
        $this->assertSame('live', $p['state']);
        $this->assertNotNull($p['editUrl']);
    }

    public function test_unassigned_queue_counts_this_month_and_assigning_clears_it(): void
    {
        $show = $this->show('2026-10-20', '18:00', null, 'Needs Host');

        $page = Livewire::test(Shows::class);
        $this->assertSame(1, $page->instance()->unassignedShows->count());

        $page->call('assignStreamer', $show->id, $this->jess->id);
        $this->assertSame(0, $page->instance()->unassignedShows->count());
    }

    public function test_filters_narrow_the_calendar(): void
    {
        $this->show('2026-10-07', '14:00', null, 'Alpha Break');
        $this->show('2026-10-08', '14:00', null, 'Beta Break');

        Livewire::test(Shows::class)
            ->set('searchQuery', 'Alpha')
            ->assertSee('Alpha Break')->assertDontSee('Beta Break')
            ->call('clearFilters')->call('goToDate', '2026-10-08')
            ->assertSee('Beta Break');
    }

    public function test_preferences_stay_with_the_current_account_and_explicit_url_wins(): void
    {
        $owner = auth()->user();
        Livewire::test(Shows::class)->call('setView', 'list')->set('searchQuery', 'remember me');
        Livewire::test(Shows::class)->assertSet('viewMode', 'list')->assertSet('searchQuery', 'remember me')
            ->assertSet('anchor', '2026-10-07');
        // Same browser session, different account's preference key.
        $other = User::factory()->create();
        $this->actingAs($other);
        $other->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        Livewire::test(Shows::class)->assertSet('viewMode', 'cards')->assertSet('searchQuery', '');
        $this->actingAs($owner);
        Livewire::withQueryParams(['view' => 'cards', 'q' => 'explicit'])
            ->test(Shows::class)->assertSet('viewMode', 'cards')->assertSet('searchQuery', 'explicit');
    }

    public function test_old_period_links_land_on_that_month(): void
    {
        Livewire::withQueryParams(['range' => 'custom', 'from' => '2026-08-01', 'to' => '2026-08-31'])
            ->test(Shows::class)
            ->assertSet('anchor', '2026-08-01')
            ->assertSee('August 2026');
    }
}
