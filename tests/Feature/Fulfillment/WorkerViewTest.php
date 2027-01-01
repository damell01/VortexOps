<?php

namespace Tests\Feature\Fulfillment;

use App\Filament\Pages\FulfillmentHome;
use App\Filament\Pages\FulfillmentMyReport;
use App\Filament\Pages\FulfillmentReports;
use App\Filament\Pages\FulfillmentStationBoard;
use App\Models\FulfillmentRun;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\StreamerLogItem;
use App\Models\User;
use App\Models\WhatnotShowOrder;
use App\Services\FulfillmentQueue;
use App\Services\FulfillmentRunService;
use App\Support\AdminModules;
use App\Support\FulfillmentNav;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * What a fulfillment worker gets: My Shows and Ready to Pack, a packing screen
 * that starts, returns and finishes a show, and a report of their own numbers.
 * The show calendar and the team tools stay with the managers.
 */
class WorkerViewTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $packer;
    private User $helper;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'fulfillment', 'fulfillment_admin', 'streamer'] as $role) Role::findOrCreate($role, 'web');
        Setting::set('enabled_admin_modules', json_encode(['streams', 'fulfillment', 'inventory']));
        AdminModules::flushMemo();
        $this->manager = User::factory()->create(['name' => 'Crystal Rice']);
        $this->manager->assignRole('fulfillment_admin');
        $this->packer = User::factory()->create(['name' => 'Dennis Packer']);
        $this->packer->assignRole('fulfillment');
        $this->helper = User::factory()->create(['name' => 'Monica Helper']);
        $this->helper->assignRole('fulfillment');
    }

    protected function tearDown(): void
    {
        AdminModules::flushMemo();
        parent::tearDown();
    }

    /** A show released for packing with one order (and one package) per buyer. */
    private function released(?array $packers = null, string $title = 'Mojo Break Football Frenzy', array $buyers = ['zoe_cards', 'alpha_rips']): FulfillmentRun
    {
        $show = Show::create(['title' => $title, 'show_date' => \App\Support\BusinessTime::local()->subDay()->toDateString(), 'status' => 'reconciled', 'is_operational' => true]);
        $streamer = Streamer::create(['name' => 'Taylor', 'status' => 'active']);
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);
        $log = StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id,
            'status' => 'admin_approved', 'approval_status' => 'approved',
            'submitted_at' => now()->subHour(), 'streamer_reviewed_at' => now()->subHour()]);
        StreamerLogItem::create(['streamer_log_entry_id' => $log->id, 'item_name' => 'Pack', 'quantity' => 1, 'packed_quantity' => 0, 'unit_cost' => 1,
            'disposition' => 'sold', 'fulfillment_status' => StreamerLogItem::FULFILLMENT_PENDING]);
        foreach ($buyers as $n => $buyer) {
            $order = WhatnotShowOrder::create(['show_id' => $show->id, 'buyer_username' => $buyer, 'whatnot_order_id' => 'ORD-' . $show->id . '-' . $n,
                'item_name' => 'Pack', 'quantity' => 1, 'total_price' => 5, 'status' => 'completed', 'show_date' => $show->show_date]);
            Shipment::create(['show_id' => $show->id, 'whatnot_order_id' => $order->id, 'buyer_username' => $buyer, 'item_count' => 1, 'status' => 'label_created']);
        }
        $show->fulfillmentUsers()->sync($packers ?? [$this->packer->id]);
        $show->forceFill(['fulfillment_ended_at' => now()])->save();

        return app(FulfillmentQueue::class)->ensureRun($show->fresh(), $this->manager->id);
    }

    // ── Pool by show date ──────────────────────────────────────────────────

    private function pooledOn(string $title, int $daysAgo): FulfillmentRun
    {
        $run = $this->released([], $title);
        $run->show->forceFill(['show_date' => \App\Support\BusinessTime::local()->subDays($daysAgo)->toDateString()])->save();

        return $run;
    }

    public function test_worker_pool_opens_today_without_hiding_assigned_work_from_other_dates(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-21 10:00:00', \App\Support\BusinessTime::zone()));
        $this->pooledOn('Oldest Day Show', 3);
        $this->pooledOn('Today Show', 0);
        $this->released(title: 'Yesterday assigned');
        $page = Livewire::actingAs($this->packer)->test(FulfillmentHome::class)
            ->assertSee('Today Show')->assertSee('Yesterday assigned')->assertDontSee('Oldest Day Show');
        $this->assertSame('2026-12-21', $page->instance()->selectedPoolDay());
        $page->call('selectPoolDay', '2026-12-21')->assertSee('Today Show')->assertDontSee('Oldest Day Show');
        $page->call('stepPoolDay', -1)->assertSee('Oldest Day Show')->assertDontSee('Today Show');
        $page->call('selectPoolDay', 'all')->assertSee('Today Show')->assertSee('Oldest Day Show');
        $page->call('selectPoolDay', 'not-a-date')->assertSet('poolDay', '')->assertSee('Today Show')->assertDontSee('Oldest Day Show');
        $page->call('selectPoolDay', 'all')->assertSee('Oldest Day Show');
        $page->call('selectPoolDay', '')->assertSee('Today Show')->assertDontSee('Oldest Day Show')->assertSee('Yesterday assigned');
    }

    public function test_worker_dashboard_uses_compact_workspace_without_manager_tools(): void
    {
        $this->released(title: 'My assigned compact row');
        $this->pooledOn('Claimable compact row', 0);
        $this->released([$this->helper->id], 'Other worker private row');
        $show = Show::create(['title'=>'Upcoming compact row','show_date'=>today()->addDay(),'start_time'=>'12:00:00','end_time'=>'14:00:00','status'=>'draft','is_operational'=>true]);
        $show->fulfillmentUsers()->attach($this->packer->id);

        Livewire::actingAs($this->packer)->test(FulfillmentHome::class)
            ->assertSeeHtml('data-vx-page="fulfillment-worker"')
            ->assertSee('My Packing Workspace')->assertSee('My assigned compact row')
            ->assertSee('Upcoming compact row')->assertSee('Claimable compact row')
            ->assertSee('My packing stats')->assertDontSee('Find a package')->assertDontSeeHtml('id="vxf-findpkg-input"')
            ->assertDontSee('Other worker private row')
            ->assertDontSeeHtml('class="pk-slider"')->assertDontSeeHtml('<th scope="col">Alerts</th>')
            ->assertDontSee('Give to a worker');
    }

    public function test_early_claim_is_exclusive_and_can_be_released_without_creating_a_run(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-21 10:00:00', \App\Support\BusinessTime::zone()));
        $show = Show::create(['title'=>'Monday break','show_date'=>'2026-12-21','start_time'=>'12:00:00',
            'end_time'=>'14:00:00','status'=>'draft','is_operational'=>true]);
        Livewire::actingAs($this->packer)->test(FulfillmentHome::class)->assertSee('Monday break')
            ->call('claimScheduledShow', $show->id)->assertSee('Upcoming assignments')->assertDontSee('Start packing');
        Livewire::actingAs($this->helper)->test(FulfillmentHome::class)->assertDontSee('Monday break')
            ->call('claimScheduledShow', $show->id);
        $this->assertSame([$this->packer->id], $show->fulfillmentUsers()->pluck('users.id')->all());
        $this->travel(3)->hours();
        Livewire::actingAs($this->packer)->test(FulfillmentHome::class)->assertSee('Live now')
            ->call('claimScheduledShow', $show->id, true)->assertSee('Claim show');
        Livewire::actingAs($this->helper)->test(FulfillmentHome::class)->call('claimScheduledShow', $show->id);
        $this->assertSame([$this->helper->id], $show->fulfillmentUsers()->pluck('users.id')->all());
        $this->assertFalse($show->fulfillmentRuns()->exists());
    }

    public function test_a_worker_returns_a_show_from_the_packing_screen_and_the_recorded_time_is_kept(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $run = $this->released();
        $board = Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->call('startPacking')->assertSee('Return to Pool');

        $this->travel(10)->minutes();
        $board->call('returnToPool')->assertRedirect(FulfillmentHome::getUrl());

        $run->refresh();
        $this->assertSame(FulfillmentRun::READY, $run->status);
        $this->assertFalse($run->show->fulfillmentUsers()->exists(), 'back in the shared pool');
        $this->assertSame(600, $run->activeSeconds(), 'the ten minutes already packed are kept');
        $this->assertSame([$this->packer->id], $run->packers()->pluck('users.id')->all(), 'the first worker stays on the record');

        // Someone else claims it, carries on, and finishes: the clock picks up where it stopped.
        $this->travel(30)->minutes(); // sitting in the pool is not packing time
        $home = Livewire::actingAs($this->helper)->test(FulfillmentHome::class)
            ->call('claimPoolRun', $run->id)->call('startPoolRun', $run->id)->assertHasNoErrors();
        $this->travel(5)->minutes();
        Livewire::actingAs($this->helper)->test(FulfillmentStationBoard::class, ['runId' => $run->id])->call('confirmDone');
        $this->assertSame(FulfillmentRun::COMPLETED, $run->fresh()->status);
        $this->assertSame(900, $run->fresh()->activeSeconds());
    }

    public function test_a_claimed_show_can_be_returned_before_packing_starts(): void
    {
        $run = $this->released();
        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->assertSee('Start Packing')->assertSee('Return to Pool')
            ->call('returnToPool')->assertRedirect(FulfillmentHome::getUrl());
        $this->assertFalse($run->show->fulfillmentUsers()->exists());
        $this->assertNull($run->fresh()->started_at, 'no packing time was invented');
    }

    public function test_finish_packing_needs_no_per_order_ticks(): void
    {
        $run = $this->released();
        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->call('startPacking')->call('confirmDone')->assertHasNoErrors();

        $run->refresh();
        $this->assertSame(FulfillmentRun::COMPLETED, $run->status);
        $this->assertNotNull($run->finished_at, 'completion is recorded automatically');
        $this->assertSame(0, $run->buyers()->where('status', '!=', 'packed')->count());
    }

    public function test_a_worker_can_report_an_issue_while_the_show_is_paused(): void
    {
        $run = $this->released();
        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->call('startPacking')->call('pause', 'break')
            ->assertSee('Resume Packing')->assertSee('Flag Issue')
            ->call('openFlag')->set('flagType', array_key_first(\App\Services\FulfillmentFlagService::CATEGORIES))
            ->set('flagDetails', 'Two boxes missing from the shelf')->call('submitFlag')->assertHasNoErrors();
        $this->assertDatabaseHas('fulfillment_flags', ['run_id' => $run->id, 'reported_by' => $this->packer->id]);
    }

    public function test_assignee_can_start_on_confirmed_end_without_orders(): void
    {
        $this->checkEarlyRelease(false);
    }

    public function test_assignee_can_start_on_report_submission_before_approval(): void
    {
        $this->checkEarlyRelease(true);
    }

    private function checkEarlyRelease(bool $report): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $show = Show::create(['title' => 'Morning cards', 'show_date' => today()->toDateString(),
            'status' => 'draft', 'is_operational' => true, 'raw_import_payload' => ['_whatnot_api_state' => 'live']]);
        $show->fulfillmentUsers()->sync([$this->packer->id]);
        $queue = app(FulfillmentQueue::class);
        $queue->sync();
        $this->assertFalse($show->fulfillmentRuns()->exists());
        if ($report) {
            $streamer = Streamer::create(['name' => 'Taylor', 'status' => 'active']);
            StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id,
                'status' => 'streamer_reviewed', 'approval_status' => 'pending_approval', 'submitted_at' => now()]);
        } else {
            $show->update(['raw_import_payload' => ['_whatnot_api_state' => 'ended']]);
        }
        $queue->sync();
        $run = $show->fulfillmentRuns()->sole();
        $this->assertSame(FulfillmentRun::READY, $run->status);
        Livewire::actingAs($this->packer)->test(FulfillmentHome::class)->assertSee('Start packing')
            ->call('startPoolRun', $run->id)->assertHasNoErrors();
        $this->assertSame(FulfillmentRun::PACKING, $run->fresh()->status);
    }

    public function test_the_ready_to_pack_notice_opens_the_assigned_worker_on_my_shows(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $run = $this->released([$this->helper->id]);
        $show = $run->show->fresh()->load('fulfillmentUsers');
        $show->fulfillmentUsers()->sync([$this->packer->id]);
        app(FulfillmentQueue::class)->announceReady($run->fresh(), $show);

        \Illuminate\Support\Facades\Notification::assertSentTo($this->packer, \App\Notifications\VortexAlert::class,
            fn ($alert) => str_starts_with($alert->title, 'Ready to pack') && str_contains((string) (array_values($alert->links)[0] ?? ''), 'packing=mine'));
    }

    public function test_a_worker_cannot_return_a_show_someone_else_holds(): void
    {
        $run = $this->released();
        app(FulfillmentRunService::class)->start($run->show, null, $this->packer);
        Livewire::actingAs($this->helper)->test(FulfillmentStationBoard::class, ['runId' => $run->id])->assertForbidden();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(FulfillmentRunService::class)->returnToPool($run->id, $this->helper);
    }

    // ── Worker dashboard ───────────────────────────────────────────────────

    public function test_a_worker_gets_only_my_shows_and_ready_to_pack(): void
    {
        $mine = $this->released(title: 'Assigned To Dennis');
        $pool = $this->released([], 'Anyone Can Claim This');
        $pool->show->update(['show_date' => \App\Support\BusinessTime::local()->toDateString()]);

        $page = Livewire::actingAs($this->packer)->test(FulfillmentHome::class)->assertOk();
        $this->assertSame(['mine' => 'My Shows', 'ready' => 'Ready to Pack'], $page->instance()->poolTabs());
        $page->assertSee('Anyone Can Claim This')->assertSee('My packing stats')
            ->assertDontSee('Upcoming Assignments')->assertDontSee('Needs you now')->assertDontSee('Live Activity')
            ->assertDontSee('Open Issues')->assertDontSee('Show Schedule')->assertDontSee('Today at a glance')->assertDontSee('Nothing needs you right now');
        // One screen: their own shows and the pool together.
        $page->assertSee('Assigned To Dennis')->assertSee('My assigned shows')->assertSee('Ready to pack');
        $page->call('selectPoolTab', 'mine')->assertSee('Assigned To Dennis');

        foreach (['upcoming', 'completed', 'issues'] as $tab) {
            Livewire::actingAs($this->packer)->test(FulfillmentHome::class)->call('selectPoolTab', $tab)->assertForbidden();
        }

        // Managers get the same screen with who is packing what, a way to give
        // a show to someone, and the show schedule one link away.
        $manager = Livewire::actingAs($this->manager)->test(FulfillmentHome::class)->assertOk()
            ->assertSee('Being packed')->assertSee('Give to a worker')->assertSee('Show schedule')
            ->assertSee('Find a package')->assertSeeHtml('id="vxf-findpkg-input"');
        $this->assertSame(['ready', 'mine', 'upcoming', 'completed', 'issues'], array_keys($manager->instance()->poolTabs()));
    }

    public function test_workers_are_refused_the_show_calendar_on_the_server(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-21 10:00:00', \App\Support\BusinessTime::zone()));
        $later = Show::create(['title' => 'Saturday Night Mega Break', 'show_date' => '2026-12-23',
            'start_time' => '18:00:00', 'end_time' => '21:00:00', 'status' => 'draft', 'is_operational' => true]);
        $later->fulfillmentUsers()->sync([$this->packer->id]);

        // An old link to the calendar opens the worker's own shows instead, listing what is coming up.
        Livewire::withQueryParams(['packing' => 'upcoming'])->actingAs($this->packer)->test(FulfillmentHome::class)
            ->assertSet('poolTab', 'mine')->assertSee('Saturday Night Mega Break')->assertSee('Waiting for show to end')
            ->assertDontSee('Weekly show schedule')->assertDontSee('Drop worker here');

        foreach ([['moveScheduleWeek', [1]], ['moveScheduleDay', [1]], ['goToScheduleDate', ['2026-12-23']], ['resetScheduleWeek', []], ['setScheduleView', ['agenda']],
            ['setScheduleCoverage', ['all']], ['assignCalendarShow', [$later->id, $this->packer->id]],
            ['saveScheduledAssignment', [$later->id]], ['assignScheduledShow', [$later->id, $this->helper->id]]] as [$method, $args]) {
            Livewire::actingAs($this->packer)->test(FulfillmentHome::class)->call($method, ...$args)->assertForbidden();
        }
        $page = Livewire::actingAs($this->packer)->test(FulfillmentHome::class);
        try {
            $page->instance()->scheduleShows;
            $this->fail('A worker read the show calendar.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame([$this->packer->id], $later->fulfillmentUsers()->pluck('users.id')->all(), 'nothing changed');

        // The manager still has the calendar.
        Livewire::withQueryParams(['packing' => 'upcoming'])->actingAs($this->manager)->test(FulfillmentHome::class)
            ->assertSet('poolTab', 'upcoming')->assertSee('Daily show schedule')->assertDontSee('Saturday Night Mega Break')
            ->call('setScheduleView', 'agenda')->assertSee('Saturday Night Mega Break')->assertSee('Weekly show schedule');
    }

    public function test_the_worker_menu_lists_only_their_work_and_their_report(): void
    {
        $this->actingAs($this->packer);
        // One page for the work (their shows and the pool), plus their report.
        $this->assertSame(['Ready to Pack', 'My Packing Report'], array_column(FulfillmentNav::links(), 0));

        $this->actingAs($this->manager);
        $labels = array_column(FulfillmentNav::links(), 0);
        foreach (['Ready to Pack', 'Reports', 'Show Schedule'] as $label) {
            $this->assertContains($label, $labels);
        }
        $this->assertNotContains('My Packing Report', $labels);
    }

    // ── My packing report ──────────────────────────────────────────────────

    /** Pack and finish a show alone, taking $minutes of packing time. */
    private function packAlone(User $worker, string $title, int $minutes, array $buyers): FulfillmentRun
    {
        $run = $this->released([$worker->id], $title, $buyers);
        $service = app(FulfillmentRunService::class);
        $service->start($run->show, null, $worker);
        $this->travel($minutes)->minutes();
        $service->confirmDone($run->id, $worker);

        return $run->fresh();
    }

    public function test_my_packing_report_shows_only_my_own_numbers(): void
    {
        $this->travelTo(now()->setTime(9, 0));
        $this->packAlone($this->packer, 'Dennis Show One', 20, ['ann', 'bob', 'cid']);
        $this->packAlone($this->packer, 'Dennis Show Two', 40, ['dee']);
        $this->packAlone($this->helper, 'Monica Only Show', 90, ['eve', 'fay', 'gus', 'hal', 'ivy']);

        $page = Livewire::actingAs($this->packer)->test(FulfillmentMyReport::class)->assertOk()
            ->assertSee('My Packing Report')->assertSee('Dennis Show One')->assertSee('Dennis Show Two')
            ->assertDontSee('Monica Only Show')->assertDontSee('Monica Helper');
        $t = $page->instance()->totals;
        $this->assertSame(2, $t['shows']);
        $this->assertSame(4, $t['packages']);
        $this->assertSame(4, $t['buyers']);
        $this->assertSame(4, $t['orders']);
        $this->assertSame(3600, $t['seconds']);
        $this->assertSame(1800, $t['avg_seconds']);
        $this->assertSame(2, $t['awaiting']);
        $this->assertSame([2], $page->instance()->weeks->pluck('shows')->all());

        $helper = Livewire::actingAs($this->helper)->test(FulfillmentMyReport::class)->assertOk()
            ->assertSee('Monica Only Show')->assertDontSee('Dennis Show One');
        $this->assertSame([1, 5, 5400], [$helper->instance()->totals['shows'], $helper->instance()->totals['packages'], $helper->instance()->totals['seconds']]);

        // Nothing on the page takes a person: a worker cannot ask for someone else.
        $this->assertFalse(property_exists(FulfillmentMyReport::class, 'userId'));
        $this->assertFalse(property_exists(FulfillmentMyReport::class, 'packerId'));

        // A manager opening it sees their own (empty) numbers, not the team's; the team is on Fulfillment Reports.
        $manager = Livewire::actingAs($this->manager)->test(FulfillmentMyReport::class)->assertOk()->assertDontSee('Dennis Show One');
        $this->assertSame(0, $manager->instance()->totals['shows']);
        Livewire::actingAs($this->manager)->test(FulfillmentReports::class)->assertOk()->assertNoRedirect()->assertSee('Packer summary');

        // Outside the period nothing is counted.
        $page->set('period', 'custom')->set('from', now()->subDays(60)->toDateString())->set('until', now()->subDays(40)->toDateString());
        $this->assertSame(0, $page->instance()->totals['shows']);

        $outsider = User::factory()->create();
        $this->actingAs($outsider)->get(FulfillmentMyReport::getUrl())->assertForbidden();
        $this->actingAs($this->packer)->get(FulfillmentMyReport::getUrl())->assertOk()->assertSee('Dennis Show Two')->assertDontSee('Monica Only Show');
    }

    public function test_a_shared_show_splits_time_and_packages_by_who_did_the_work(): void
    {
        $this->travelTo(now()->setTime(9, 0));
        $run = $this->released(null, 'Handed Over Show', ['ann', 'bob', 'cid', 'dee']);
        $service = app(FulfillmentRunService::class);
        $service->start($run->show, null, $this->packer);
        $buyers = $run->buyers()->orderBy('id')->get();
        $service->markPacked($run->id, $buyers[0]->id, $this->packer);
        $this->travel(10)->minutes();
        $service->returnToPool($run->id, $this->packer);

        $this->travel(15)->minutes();
        $service->claimReadyRun($run->id, $this->helper);
        $service->start($run->show->fresh(), null, $this->helper);
        $service->markPacked($run->id, $buyers[1]->id, $this->helper);
        $this->travel(30)->minutes();
        $service->confirmDone($run->id, $this->helper); // the two buyers left are confirmed at finish

        $this->assertSame(2400, $run->fresh()->activeSeconds());
        $team = Livewire::actingAs($this->manager)->test(FulfillmentReports::class)->instance()->packers->keyBy('user.id');
        $this->assertSame(1, $team[$this->packer->id]['packages']);
        $this->assertSame(3, $team[$this->helper->id]['packages']);
        $this->assertSame(3, $team[$this->helper->id]['buyers']);
        $this->assertSame(0.17, $team[$this->packer->id]['hours']);
        $this->assertSame(0.5, $team[$this->helper->id]['hours']);
        $dennis = Livewire::actingAs($this->packer)->test(FulfillmentMyReport::class)->instance()->totals;
        $monica = Livewire::actingAs($this->helper)->test(FulfillmentMyReport::class)->instance()->totals;
        $this->assertSame([1, 1, 600], [$dennis['shows'], $dennis['packages'], $dennis['seconds']]);
        $this->assertSame([1, 3, 1800], [$monica['shows'], $monica['packages'], $monica['seconds']]);
        Livewire::actingAs($this->packer)->test(FulfillmentMyReport::class)->assertSee('shared show, your part')->assertDontSee('Monica Helper');
    }

    public function test_workers_are_sent_from_team_reports_to_their_own_report(): void
    {
        Livewire::actingAs($this->packer)->test(FulfillmentReports::class)->assertRedirect(FulfillmentMyReport::getUrl());
        $this->actingAs($this->packer)->get(FulfillmentReports::getUrl())->assertRedirect(FulfillmentMyReport::getUrl());
        $finished = $this->packAlone($this->packer, 'Dennis Finished Show', 5, ['ann']);
        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $finished->id])
            ->assertSee('My packing report')->assertDontSee('Open show log');
    }
}
