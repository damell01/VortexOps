<?php

namespace Tests\Feature\Shows;

use App\Filament\Resources\StreamerLogResource\Pages\ListStreamerLogEntries;
use App\Models\Setting;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The inbox tabs narrow the inbox; they never widen it. Historical filed
 * reports can need attention, while pre-cutoff drafts remain out of scope.
 */
class InboxTabsKeepScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_needs_attention_lists_only_what_it_counts(): void
    {
        $this->enableAdminModules();
        $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));
        $today = \App\Support\BusinessTime::local()->startOfDay()->toImmutable();
        Setting::set('show_reports_required_from', $today->subDays(3)->toDateString());

        $streamer = Streamer::create(['name' => 'Scope Streamer', 'status' => 'active']);
        $old = Show::create(['title' => 'Before The Start', 'show_date' => $today->subDays(10)->toDateString()]);
        $new = Show::create(['title' => 'After The Start', 'show_date' => $today->subDay()->toDateString()]);
        $oldDraft = Show::create(['title' => 'Unfiled Historical Show', 'show_date' => $today->subDays(11)->toDateString()]);
        $draft = StreamerLogEntry::create(['show_id' => $oldDraft->id, 'streamer_id' => $streamer->id, 'status' => 'pending']);
        $before = StreamerLogEntry::create(['show_id' => $old->id, 'streamer_id' => $streamer->id, 'status' => 'changes_requested']);
        $after = StreamerLogEntry::create(['show_id' => $new->id, 'streamer_id' => $streamer->id, 'status' => 'changes_requested']);

        $page = Livewire::test(ListStreamerLogEntries::class)->set('activeTab', 'attention');

        $listed = (fn () => $this->getFilteredSortedTableQuery())->call($page->instance())->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$after->id, $before->id], $listed);
        $this->assertSame(count($listed), $page->instance()->tabCounts()['attention']);
        $this->assertSame(2, $page->instance()->tabCounts()['all']);
        $this->assertNotContains($draft->id, $listed);
    }
}
