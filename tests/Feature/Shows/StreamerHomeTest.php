<?php

namespace Tests\Feature\Shows;

use App\Livewire\StreamerHome;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The streamer's home: next show, numbers, and every report as a card. */
class StreamerHomeTest extends TestCase
{
    use RefreshDatabase;

    private Streamer $streamer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAdminModules();
        Role::firstOrCreate(['name' => 'streamer', 'guard_name' => 'web']);
        $user = User::factory()->create(['name' => 'Trey Card', 'timezone' => 'UTC']);
        $user->assignRole('streamer');
        $this->streamer = Streamer::updateOrCreate(['user_id' => $user->id], ['name' => 'Trey Card', 'status' => 'active', 'user_id' => $user->id]);
        $this->actingAs($user->fresh());
    }

    protected function show(string $title, string $date, ?string $status = null, array $entry = []): Show
    {
        $show = Show::create(['title' => $title, 'show_date' => $date, 'status' => 'reconciled', 'gross_revenue' => 100]);
        $show->streamers()->attach($this->streamer->id, ['is_primary' => true]);
        if ($status) {
            StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $this->streamer->id, 'status' => $status] + $entry);
        }

        return $show;
    }

    /** A card, rather than the title anywhere — the clock's show picker lists titles too. */
    private function card(Show $show): string
    {
        return 'wire:key="vsh-show-' . $show->id . '"';
    }

    public function test_reports_sort_into_their_tabs(): void
    {
        $unlogged = $this->show('Unlogged Show', now()->subDay()->toDateString());
        $sentBack = $this->show('Sent Back Show', now()->subDays(2)->toDateString(), 'changes_requested', ['submitted_at' => now()]);
        $filed = $this->show('Filed Show', now()->subDays(3)->toDateString(), 'streamer_reviewed', ['submitted_at' => now()]);

        $page = Livewire::test(StreamerHome::class)
            ->assertSee('My Dashboard')->assertDontSee('Welcome back')
            ->assertSeeHtml($this->card($unlogged))->assertSee('Not started')->assertSee('Log hours & items')
            ->assertDontSeeHtml($this->card($filed));

        $page->call('setTab', 'changes')->assertSeeHtml($this->card($sentBack))->assertSee('Fix report')->assertDontSeeHtml($this->card($unlogged));
        $page->call('setTab', 'submitted')->assertSeeHtml($this->card($filed))->assertSee('View report')->assertDontSeeHtml($this->card($unlogged));
        $page->call('setTab', 'all')->assertSeeHtml($this->card($unlogged))->assertSeeHtml($this->card($sentBack))->assertSeeHtml($this->card($filed));
    }

    public function test_cards_page_six_at_a_time(): void
    {
        $shows = collect(range(1, 8))->map(fn ($i) => $this->show("Paged Show {$i}", now()->subDays($i)->toDateString()));

        Livewire::test(StreamerHome::class)
            ->assertSee('Showing 1–6 of 8 shows')
            ->assertSeeHtml($this->card($shows[0]))->assertDontSeeHtml($this->card($shows[7]))
            ->call('nextPage')
            ->assertSeeHtml($this->card($shows[7]))->assertDontSeeHtml($this->card($shows[0]));
    }

    public function test_profit_per_hour_uses_only_matching_hours_and_recorded_costs(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-12 18:00:00 UTC'));

        $expectedCost = $this->show('Recorded cost', '2026-12-09', 'admin_approved', ['product_cost' => 100]);
        $explicitZero = $this->show('Free inventory', '2026-12-09', 'admin_approved', ['product_cost' => 0]);
        $unapprovedCost = $this->show('Cost still pending', '2026-12-09', 'streamer_reviewed', ['product_cost' => 50]);
        $missingEarnings = $this->show('Earnings still pending', '2026-12-09', 'admin_approved', ['product_cost' => 75]);

        Show::withoutEvents(function () use ($expectedCost, $explicitZero, $unapprovedCost, $missingEarnings): void {
            $expectedCost->update(['gross_revenue' => 600, 'completed_earnings' => 400, 'show_duration' => 120]);
            $explicitZero->update(['gross_revenue' => 400, 'completed_earnings' => 160, 'show_duration' => 120]);
            $unapprovedCost->update(['gross_revenue' => 1400, 'completed_earnings' => 800, 'show_duration' => 180]);
            $missingEarnings->update(['gross_revenue' => 800, 'whatnot_net' => 0, 'completed_earnings' => null, 'show_duration' => 60]);
        });

        $component = Livewire::test(StreamerHome::class)
            ->assertSee('Gross profit / streaming hour')
            ->assertSee('Gross profit/hour includes 2 shows with recorded costs and hours.');
        $numbers = $component->instance()->numbers();
        $this->assertSame(4, $numbers['timed_shows']);
        $this->assertSame(8.0, $numbers['hours']);
        $this->assertSame(400.0, $numbers['gross_per_hour']);
        $this->assertSame(2, $numbers['profit_timed_shows']);
        $this->assertSame(115.0, $numbers['profit_per_hour']);
        $this->assertSame(1, $numbers['earnings_pending']);
    }

    public function test_the_next_show_counts_down(): void
    {
        $show = $this->show('Tomorrow Night Breaks', now()->addDay()->toDateString());
        $show->update(['start_time' => now()->addDay()->setTime(19, 0)]);

        Livewire::test(StreamerHome::class)
            ->assertSee('Next show')
            ->assertSee('Tomorrow Night Breaks')
            ->assertSee('vsh-count', false);
    }
}
