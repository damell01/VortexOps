<?php

namespace Tests\Feature\Fulfillment;

use App\Filament\Pages\FulfillmentActivity;
use App\Filament\Pages\FulfillmentHome;
use App\Filament\Pages\FulfillmentStationBoard;
use App\Models\FulfillmentEvent;
use App\Models\FulfillmentRun;
use App\Models\FulfillmentStation;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\StreamerLogItem;
use App\Models\User;
use App\Models\WhatnotShowOrder;
use App\Services\FulfillmentFlagService;
use App\Services\FulfillmentQueue;
use App\Services\FulfillmentRunService;
use App\Services\FulfillmentScheduleService;
use App\Support\AdminModules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * The Fulfillment Center end to end: open a show, start packing, letter the
 * buyers, pack, flag, finish, approve, and everything recorded on the way.
 */
class FulfillmentCenterWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $packer;
    private User $helper;
    private FulfillmentStation $station;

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
        $this->station = FulfillmentStation::query()->orderBy('sort')->firstOrFail();
    }

    protected function tearDown(): void
    {
        AdminModules::flushMemo();
        parent::tearDown();
    }

    /** An ended show with an approved report, orders for the given buyers, and optional shipments. */
    private function show(array $buyers = ['zoe_cards' => 1, 'Alpha_Rips' => 2, 'bigpullz' => 1], bool $shipments = true, ?string $date = null): Show
    {
        $show = Show::create(['title' => 'Big Giveys Top Hit Tuesday', 'show_date' => $date ?? today()->subDay()->toDateString(), 'status' => 'reconciled', 'is_operational' => true]);
        $streamer = Streamer::create(['name' => 'Jason', 'status' => 'active']);
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);
        $log = StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'admin_approved', 'approval_status' => 'approved',
            'submitted_at' => now()->subHour(), 'streamer_reviewed_at' => now()->subHour()]);
        StreamerLogItem::create(['streamer_log_entry_id' => $log->id, 'item_name' => 'Pack', 'quantity' => 1, 'packed_quantity' => 0, 'unit_cost' => 1,
            'disposition' => 'sold', 'fulfillment_status' => StreamerLogItem::FULFILLMENT_PENDING]);
        $n = 0;
        foreach ($buyers as $username => $orders) {
            for ($i = 0; $i < $orders; $i++) {
                $n++;
                $order = WhatnotShowOrder::create(['show_id' => $show->id, 'buyer_username' => $username, 'whatnot_order_id' => 'ORD-' . $show->id . '-' . $n,
                    'item_name' => 'Pack', 'quantity' => 1, 'total_price' => 5, 'status' => 'completed', 'show_date' => $show->show_date]);
                if ($shipments) {
                    Shipment::create(['show_id' => $show->id, 'whatnot_order_id' => $order->id, 'buyer_username' => $username, 'item_count' => 1, 'status' => 'label_created']);
                }
            }
        }
        $show->fulfillmentUsers()->sync([$this->packer->id]);

        return $show->fresh();
    }

    public function test_scheduled_reservation_is_not_a_packing_run_and_releases_when_show_ends(): void
    {
        $show = Show::create(['title'=>'Upcoming imported show','show_date'=>today()->addDays(3)->toDateString(),
            'start_time'=>'18:00:00','end_time'=>'21:00:00','status'=>'draft','is_operational'=>true]);
        $service = app(FulfillmentRunService::class);
        $queue = app(FulfillmentQueue::class);
        $date = $show->show_date->toDateString();
        $service->reserveShow($show,$this->packer->id,$this->manager);
        $this->assertSame([$this->packer->id],$show->fulfillmentUsers()->pluck('users.id')->all());
        $this->assertFalse($show->fulfillmentRuns()->exists());
        $this->assertFalse($queue->readyShowsQuery()->whereKey($show->id)->exists());
        $service->reserveShow($show,$this->helper->id,$this->manager);
        $this->assertSame([$this->helper->id],$show->fulfillmentUsers()->pluck('users.id')->all());
        $service->reserveShow($show,null,$this->manager);
        $this->assertFalse($show->fulfillmentUsers()->exists());
        $service->reserveShow($show,$this->packer->id,$this->manager);
        $this->assertSame($date,$show->fresh()->show_date->toDateString());
        $this->assertSame('18:00',$show->fresh()->start_time->format('H:i'));
        $this->assertSame('21:00',$show->fresh()->end_time->format('H:i'));
        $show->forceFill(['show_date'=>today()->toDateString(),'fulfillment_ended_at'=>now()])->save();
        $this->assertTrue($queue->readyShowsQuery()->whereKey($show->id)->exists());
        $queue->sync();
        $run = $show->fulfillmentRuns()->sole();
        $this->assertSame(FulfillmentRun::READY,$run->status);
        $this->assertNotNull($run->ready_notified_at);
        $queue->sync();
        $this->assertSame(1,$show->fulfillmentRuns()->count());
        $this->assertSame([$this->packer->id],$show->fulfillmentUsers()->pluck('users.id')->all());
    }

    public function test_scheduled_reservation_rejects_worker_without_manager_permission(): void
    {
        $show = Show::create(['title'=>'Future show','show_date'=>today()->addDays(3)->toDateString(),'status'=>'draft','is_operational'=>true]);
        $this->expectException(HttpException::class);
        app(FulfillmentRunService::class)->reserveShow($show,$this->packer->id,$this->packer);
    }

    public function test_pool_claim_release_and_resume_preserves_history_and_excludes_waiting_time(): void
    {
        $show = $this->show();
        $show->fulfillmentUsers()->sync([]);
        $service = app(FulfillmentRunService::class);
        $this->freezeTime();
        $id = $service->start($show, null, $this->packer);
        $this->assertSame([$this->packer->id], $show->fulfillmentUsers()->pluck('users.id')->all());
        $original = FulfillmentRun::findOrFail($id)->started_at;
        $this->travel(10)->minutes();
        $service->returnToPool($id, $this->packer);
        $this->assertSame(FulfillmentRun::READY, FulfillmentRun::findOrFail($id)->status);
        $this->assertSame(0, $show->fulfillmentUsers()->count());
        $this->assertFalse(\App\Support\FulfillmentAccess::canWorkRun($this->packer, $id));
        $this->travel(20)->minutes();
        $this->assertSame(600, FulfillmentRun::findOrFail($id)->activeSeconds());
        $this->assertSame($id, $service->start($show->fresh(), null, $this->helper));
        $this->travel(5)->minutes();
        $service->confirmDone($id, $this->helper);
        $run = FulfillmentRun::findOrFail($id);
        $this->assertSame(FulfillmentRun::COMPLETED, $run->status);
        $this->assertTrue($original->equalTo($run->started_at));
        $this->assertSame(900, $run->activeSeconds());
        $this->assertEqualsCanonicalizing([$this->packer->id, $this->helper->id], $run->packers()->pluck('users.id')->all());
    }

    public function test_second_pool_claim_is_rejected_without_changing_assignment(): void
    {
        $show = $this->show();
        $show->fulfillmentUsers()->sync([]);
        $service = app(FulfillmentRunService::class);
        $id = $service->start($show, null, $this->packer);
        try {
            $service->start($show->fresh(), null, $this->helper);
            $this->fail('A second worker must not be able to claim an active show.');
        } catch (ValidationException $e) {
            $this->assertSame([$this->packer->id], $show->fulfillmentUsers()->pluck('users.id')->all());
            $this->assertSame(FulfillmentRun::PACKING, FulfillmentRun::findOrFail($id)->status);
            $this->assertSame(1, FulfillmentRun::where('show_id',$show->id)->count());
        }
    }

    private function started(?Show $show = null, ?User $by = null): FulfillmentRun
    {
        $show ??= $this->show();
        $id = app(FulfillmentRunService::class)->start($show, $this->station->id, $by ?? $this->packer);

        return FulfillmentRun::query()->findOrFail($id);
    }

    public function test_assigned_packer_can_finish_without_imported_buyers_and_manager_can_verify_worksheet(): void
    {
        $business = \App\Models\Business::create(['name'=>'Fulfillment payroll test']);
        $this->packer->streamer()->update(['business_id'=>$business->id,'member_type'=>'fulfillment']);
        $run = $this->started($this->show([], false));
        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->call('confirmDone');
        $run->refresh();
        $this->assertSame(FulfillmentRun::COMPLETED, $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertNull($run->station_occupied_id);
        $this->assertNotEmpty($run->discrepancies);

        Livewire::actingAs($this->manager)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->set('reportedShipments', 3)->set('reportedPwes', 2)
            ->set('hardCopyVerified', true)->call('verifyWorksheet')
            ->call('handoffToPayroll')->assertHasNoErrors();
        $this->assertNotNull($run->fresh()->payroll_handoff_at);
    }

    public function test_wheres_this_package_finds_a_buyer_by_name_order_or_tracking_and_says_if_it_is_packed(): void
    {
        $run = $this->started($this->show(['zoe_cards' => 1, 'Alpha_Rips' => 2], true));
        $alpha = $run->buyers()->where('buyer_username', 'Alpha_Rips')->firstOrFail();
        app(FulfillmentRunService::class)->markPacked($run->id, $alpha->id, $this->packer);
        Shipment::query()->where('show_id', $run->show_id)->where('buyer_username', 'zoe_cards')->update(['tracking_number' => '9400111899223344556677', 'status' => 'in_transit']);
        $zoeOrder = WhatnotShowOrder::query()->where('show_id', $run->show_id)->where('buyer_username', 'zoe_cards')->value('whatnot_order_id');

        $home = Livewire::actingAs($this->manager)->test(FulfillmentHome::class);
        $home->set('packageSearch', 'al')->assertSee('at least 3 characters');

        $hits = $home->set('packageSearch', 'alpha')->instance()->packageHits;
        $this->assertCount(1, $hits, 'one row per buyer per show, however many orders');
        $this->assertSame($alpha->letter, $hits[0]['letter']);
        $this->assertStringStartsWith('Packed by', $hits[0]['state']);
        $this->assertCount(2, $hits[0]['orders']);
        $home->assertSee('Alpha_Rips')->assertSee('Open show');

        foreach (['9400111899223', $zoeOrder, '@zoe'] as $term) {
            $hits = $home->set('packageSearch', $term)->instance()->packageHits;
            $this->assertSame('zoe_cards', $hits[0]['buyer'] ?? null, "found by {$term}");
            $this->assertSame('Waiting to be packed', explode(' · ', $hits[0]['state'])[0]);
        }
        $this->assertSame('In Transit', $hits[0]['ship_status']);
        $home->set('packageSearch', 'nobody-here')->assertSee('Nothing matches');
    }

    public function test_shipping_desk_shows_a_sticky_print_bar_once_labels_are_picked(): void
    {
        $show = $this->show(['zoe_cards' => 1, 'Alpha_Rips' => 1], true);
        $ids = Shipment::query()->where('show_id', $show->id)->pluck('id');
        foreach ($ids as $id) Shipment::query()->whereKey($id)->update(['raw_payload' => json_encode(['documents' => ['label_url' => 'https://example.com/l'.$id.'.pdf']])]);

        $desk = Livewire::actingAs($this->manager)->test(\App\Filament\Resources\FulfillmentResource\Pages\ShippingDesk::class, ['record' => $show->id])
            ->assertDontSeeHtml('vxsd-printbar');
        $desk->set('selectedShipmentIds', $ids->map(fn ($id) => (string) $id)->all())
            ->assertSeeHtml('class="vxsd-printbar"')->assertSeeText('2 labels selected')->assertSee('Print selected')
            ->assertSeeHtml('id="vxsd-batch"');
        $desk->call('preparePrintBatch')->assertSet('selectedShipmentIds', [])->assertDontSeeHtml('class="vxsd-printbar"');
        $this->assertCount(2, $desk->get('printDocuments'));
    }

    public function test_the_floor_pulse_moves_on_every_change_and_the_tv_feed_answers_same_when_nothing_did(): void
    {
        $run = $this->started();
        $v1 = $this->actingAs($this->manager)->getJson(route('fulfillment.pulse'))->assertOk()->json('v');
        $this->assertSame($v1, $this->getJson(route('fulfillment.pulse'))->json('v'), 'steady while nothing happens');

        $feed = $this->getJson(route('fulfillment.whiteboard.feed'))->assertOk();
        $this->assertSame($v1, $feed->json('v'));
        $this->assertArrayHasKey('now', $feed->json(), 'a full board without since');
        $this->getJson(route('fulfillment.whiteboard.feed', ['since' => $v1]))->assertExactJson(['same' => true, 'v' => $v1]);

        $buyer = $run->buyers()->firstOrFail();
        app(FulfillmentRunService::class)->markPacked($run->id, $buyer->id, $this->packer);
        $v2 = $this->getJson(route('fulfillment.pulse'))->json('v');
        $this->assertNotSame($v1, $v2, 'packing a buyer moves the pulse');
        $this->assertArrayHasKey('now', $this->getJson(route('fulfillment.whiteboard.feed', ['since' => $v1]))->json(), 'an old version gets the new board');

        $this->actingAs(User::factory()->create())->getJson(route('fulfillment.pulse'))->assertForbidden();
    }

    public function test_buyers_are_lettered_by_username_initial_once_per_username_with_orders_grouped(): void
    {
        $run = $this->started($this->show(['zoe_cards' => 1, 'Alpha_Rips' => 2, 'bigpullz' => 1, 'alpha_rips' => 1]));
        $buyers = $run->buyers()->get();

        // Case-insensitive: Alpha_Rips and alpha_rips are one buyer with three orders.
        // The letter is the username's initial (the camera label).
        $this->assertSame(['A', 'B', 'Z'], $buyers->pluck('letter')->all());
        $this->assertSame(['Alpha_Rips', 'bigpullz', 'zoe_cards'], $buyers->pluck('buyer_username')->all());
        $this->assertSame(3, $buyers->first()->order_count);
        $this->assertSame(3, $buyers->first()->package_count);
        $this->assertSame(5, $run->fresh()->expected_packages);
        $this->assertSame(3, $run->fresh()->buyer_count);
    }

    public function test_shared_initials_are_allowed_and_letters_stay_put_after_packing_starts(): void
    {
        $names = [];
        foreach (range(1, 28) as $i) $names[sprintf('buyer%02d', $i)] = 1;
        $show = $this->show($names, false);
        $run = $this->started($show);
        // 28 buyers all starting with "b": one shared letter, packing still starts.
        $this->assertSame(28, $run->buyers()->where('letter', 'B')->count());

        // A later order sync must not relabel a started run.
        WhatnotShowOrder::create(['show_id' => $show->id, 'buyer_username' => 'aaa_first', 'whatnot_order_id' => 'LATE-1', 'item_name' => 'Pack', 'quantity' => 1, 'total_price' => 5, 'status' => 'completed', 'show_date' => $show->show_date]);
        $this->assertSame('B', $run->buyers()->where('buyer_username', 'buyer01')->value('letter'));
        $this->assertFalse($run->buyers()->where('buyer_username', 'aaa_first')->exists());
    }

    public function test_start_records_station_worker_time_and_an_activity_trail(): void
    {
        $this->travelTo(now()->setTime(14, 5));
        $run = $this->started();

        $this->assertSame(FulfillmentRun::PACKING, $run->status);
        $this->assertSame($this->station->id, $run->station_occupied_id);
        $this->assertEquals(now()->toDateTimeString(), $run->started_at->toDateTimeString());
        $this->assertTrue($run->packers->contains($this->packer));
        $this->assertSame(['ready', 'started', 'buyers_loaded'], FulfillmentEvent::query()->where('run_id', $run->id)->orderBy('id')->pluck('type')->all());
    }

    public function test_a_package_marked_packed_twice_counts_once(): void
    {
        $run = $this->started();
        $package = $run->packages()->firstOrFail();
        $service = app(FulfillmentRunService::class);
        $service->packPackage($run->id, $package->id, $this->packer);
        $service->packPackage($run->id, $package->id, $this->packer);

        $this->assertSame(1, $run->fresh()->completed_packages);
        $this->assertSame(1, FulfillmentEvent::query()->where('run_id', $run->id)->where('type', 'package_packed')->count());
    }

    public function test_shared_show_credits_each_package_to_whoever_packed_it(): void
    {
        $show = $this->show();
        $show->fulfillmentUsers()->sync([$this->packer->id, $this->helper->id]);
        $run = $this->started($show);
        $service = app(FulfillmentRunService::class);
        $buyers = $run->buyers()->get();
        $service->markPacked($run->id, $buyers[0]->id, $this->packer);   // Alpha: 2 packages
        $service->markPacked($run->id, $buyers[1]->id, $this->helper);   // bigpullz: 1
        $service->markPacked($run->id, $buyers[1]->id, $this->packer);   // already packed: no-op

        $credit = DB::table('fulfillment_run_packages')->where('run_id', $run->id)->where('status', 'packed')
            ->select('packed_by', DB::raw('COUNT(*) as n'))->groupBy('packed_by')->pluck('n', 'packed_by');
        $this->assertSame(2, (int) $credit[$this->packer->id]);
        $this->assertSame(1, (int) $credit[$this->helper->id]);
        $this->assertSame(3, $run->fresh()->completed_packages);
        $this->assertSame($this->helper->id, $buyers[1]->fresh()->packed_by);
    }

    public function test_a_blocking_issue_holds_the_buyer_and_the_show_until_resolved(): void
    {
        $run = $this->started();
        $buyer = $run->buyers()->firstOrFail();
        $flags = app(FulfillmentFlagService::class);
        $flagId = $flags->report($this->packer, $run->show_id, 'missing_item', 'Not on the shelf', $run->id, $buyer->id, 'ORD-1');
        $this->assertSame('held', $buyer->fresh()->status);

        try {
            app(FulfillmentRunService::class)->markPacked($run->id, $buyer->id, $this->packer);
            $this->fail('A held buyer was packed.');
        } catch (ValidationException) {
        }
        foreach ($run->buyers()->where('id', '!=', $buyer->id)->get() as $other) {
            app(FulfillmentRunService::class)->markPacked($run->id, $other->id, $this->packer);
        }
        $this->expectFinishBlocked($run);

        // Only a manager resolves it.
        try {
            $flags->resolve($this->packer, $flagId, 'found it');
            $this->fail('A packer resolved an issue.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $flags->resolve($this->manager, $flagId, 'Found in the back room');
        $this->assertSame('waiting', $buyer->fresh()->status);
        app(FulfillmentRunService::class)->markPacked($run->id, $buyer->id, $this->packer);
        app(FulfillmentRunService::class)->finish($run->id, $this->packer);
        $this->assertSame(FulfillmentRun::COMPLETED, $run->fresh()->status);
        $this->assertContains('issue_resolved', FulfillmentEvent::query()->where('run_id', $run->id)->pluck('type')->all());
    }

    private function expectFinishBlocked(FulfillmentRun $run): void
    {
        try {
            app(FulfillmentRunService::class)->finish($run->id, $this->packer);
            $this->fail('Finished with an open blocking issue.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Resolve open issues', collect($e->errors())->flatten()->first());
        }
    }

    public function test_finish_records_completion_frees_the_station_and_only_managers_approve(): void
    {
        $this->travelTo(now()->setTime(14, 5));
        $run = $this->started();
        foreach ($run->buyers()->get() as $buyer) app(FulfillmentRunService::class)->markPacked($run->id, $buyer->id, $this->packer);
        $this->travelTo(now()->setTime(16, 12));
        app(FulfillmentRunService::class)->finish($run->id, $this->packer);
        $run->refresh();

        $this->assertSame(FulfillmentRun::COMPLETED, $run->status);
        $this->assertNull($run->station_occupied_id);
        $this->assertSame('16:12', $run->finished_at->format('H:i'));
        $this->assertSame(4, $run->completed_packages);
        $this->assertNull($run->discrepancies);

        app(FulfillmentRunService::class)->acknowledge($run->id, $this->packer);
        try {
            app(FulfillmentRunService::class)->approve($run->id, $this->packer);
            $this->fail('A packer approved their own record.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        app(FulfillmentRunService::class)->approve($run->id, $this->manager, 'Counts match the labels');
        $run->refresh();
        $this->assertSame(FulfillmentRun::APPROVED, $run->status);
        $this->assertNotNull($run->acknowledged_at);
        $this->assertSame($this->manager->id, $run->approved_by);
    }

    public function test_packer_reviews_the_show_and_confirms_it_is_done_in_one_step(): void
    {
        $run = $this->started();
        $first = $run->buyers()->first();
        app(FulfillmentRunService::class)->markPacked($run->id, $first->id, $this->packer);

        $board = Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->assertDontSee('camera')->assertDontSee('recorded for you')
            ->call('openReview')
            ->assertSet('reviewing', true)
            ->assertSee('Is Big Giveys Top Hit Tuesday done?')
            ->assertSee('I confirm packing for this show is complete.')
            ->call('confirmDone')->assertSet('reviewing', false);
        $this->assertSame(0, $run->buyers()->where('status', '!=', 'packed')->count());

        $run->refresh();
        $this->assertSame(FulfillmentRun::COMPLETED, $run->status);
        $this->assertSame($this->packer->id, $run->acknowledged_by);
        $board->assertSee('Waiting for the fulfillment admin');
    }

    public function test_fulfillment_admin_reviews_the_show_full_screen_and_signs_it_off_with_one_confirm(): void
    {
        $run = $this->started();
        foreach ($run->buyers()->get() as $buyer) app(FulfillmentRunService::class)->markPacked($run->id, $buyer->id, $this->packer);
        app(FulfillmentRunService::class)->confirmDone($run->id, $this->packer);

        // Home lists it for the admin, not for packers.
        Livewire::withQueryParams(['view' => 'today'])->actingAs($this->manager)->test(FulfillmentHome::class)->assertSee('Ready for sign-off')->assertSee('Big Giveys Top Hit Tuesday');
        Livewire::actingAs($this->packer)->test(FulfillmentHome::class)->assertDontSee('Ready for sign-off');

        // A packer can't open the review or sign off.
        Livewire::withQueryParams(['signoff' => $run->id])->actingAs($this->packer)->test(FulfillmentActivity::class)->assertDontSee('Sign off show');
        try {
            app(FulfillmentRunService::class)->signOff($run->id, $this->packer);
            $this->fail('A packer signed off.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $page = Livewire::withQueryParams(['signoff' => $run->id])->actingAs($this->manager)->test(FulfillmentActivity::class)
            ->assertSee('Final sign-off')->assertSee('Buyers &amp; packages', false)->assertSee('Alpha_Rips')->assertSee('#ORD-')
            ->assertSee('Packer confirmed done')->assertSee('Sign off show')->assertDontSee('Type your full name');

        $page->set('signoffNote', 'Counts match')->call('signOff')->assertSee('Signed off by Crystal Rice')->assertSee('Print record');
        $run->refresh();
        $this->assertSame(FulfillmentRun::APPROVED, $run->status);
        $this->assertSame($this->manager->id, $run->approved_by);
        $this->assertSame('Counts match', $run->approval_notes);
        $this->actingAs($this->manager)->get(route('fulfillment.run.print', $run))->assertOk()->assertSee('Final sign-off: Crystal Rice', false);
        $page->call('closeSignoff')->assertSet('signoffId', null);
    }

    public function test_fulfillment_admin_lands_on_home_and_signs_off_from_the_queue_there(): void
    {
        $run = $this->started();
        foreach ($run->buyers()->get() as $buyer) app(FulfillmentRunService::class)->markPacked($run->id, $buyer->id, $this->packer);
        app(FulfillmentRunService::class)->confirmDone($run->id, $this->packer);

        // Signing in lands fulfillment people on Fulfillment Home.
        Livewire::actingAs($this->manager)->test(\App\Filament\Pages\DashboardImproved::class)->assertRedirect(FulfillmentHome::getUrl());
        Livewire::actingAs($this->packer)->test(\App\Filament\Pages\DashboardImproved::class)->assertRedirect(FulfillmentHome::getUrl());

        Livewire::withQueryParams(['view' => 'today'])->actingAs($this->manager)->test(FulfillmentHome::class)
            ->assertSee('Review sign-offs')->assertSee('Ready for sign-off')->assertSee('Review &amp; sign off', false)->assertDontSee('Sign off show')
            ->call('openSignoff', $run->id)->assertSet('signoffId', $run->id);
        // The review draws over Home (it lives in its own island, rendered with the page).
        $home = Livewire::withQueryParams(['signoff' => $run->id])->actingAs($this->manager)->test(FulfillmentHome::class)
            ->assertSee('Buyers &amp; packages', false)->assertSee('Sign off show')
            ->call('signOff');
        $this->assertSame(FulfillmentRun::APPROVED, $run->fresh()->status);
        Livewire::withQueryParams(['signoff' => $run->id])->actingAs($this->manager)->test(FulfillmentHome::class)
            ->assertSee('Signed off by Crystal Rice')->assertSee('Review sign-offs')->assertSee('No finished shows are waiting for sign-off.')->assertDontSee('Ready for sign-off');
        $home->call('closeSignoff')->assertSet('signoffId', null);
        $this->assertSame(FulfillmentRun::APPROVED, $run->fresh()->status);
    }

    public function test_open_issues_block_the_sign_off(): void
    {
        $run = $this->started();
        foreach ($run->buyers()->get() as $buyer) app(FulfillmentRunService::class)->markPacked($run->id, $buyer->id, $this->packer);
        app(FulfillmentRunService::class)->confirmDone($run->id, $this->packer);
        app(FulfillmentFlagService::class)->report($this->manager, $run->show_id, 'damaged', 'Dent on a top loader', $run->id, null, null, null, false);

        Livewire::withQueryParams(['signoff' => $run->id])->actingAs($this->manager)->test(FulfillmentActivity::class)
            ->assertSee('before signing off')->call('signOff');
        $this->assertSame(FulfillmentRun::COMPLETED, $run->fresh()->status);
    }

    public function test_pause_time_is_left_out_of_packing_time(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $run = $this->started();
        $this->travelTo(now()->setTime(10, 30));
        app(FulfillmentRunService::class)->pause($run->id, $this->packer, 'Lunch');
        $this->travelTo(now()->setTime(11, 0));
        app(FulfillmentRunService::class)->resume($run->id, $this->packer);
        $this->travelTo(now()->setTime(11, 15));

        $this->assertSame(1800, $run->fresh()->paused_seconds);
        $this->assertSame(45 * 60, $run->fresh()->activeSeconds());
    }

    public function test_pause_reasons_are_kept_shown_and_totalled(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $run = $this->started();
        app(FulfillmentRunService::class)->pause($run->id, $this->packer, 'break', 'coffee');
        $this->assertSame('break', $run->fresh()->pause_reason);
        $feed = app(\App\Http\Controllers\FulfillmentWhiteboardController::class)->payload();
        $this->assertSame('Break', collect($feed['stations'])->firstWhere('status', 'paused')['pause_reason']);
        $this->assertSame('paused · Break', collect($feed['activity'])->firstWhere('type', 'paused')['text']);

        $this->travelTo(now()->setTime(10, 20));
        app(FulfillmentRunService::class)->resume($run->id, $this->packer);
        $this->assertNull($run->fresh()->pause_reason);
        app(FulfillmentRunService::class)->pause($run->id, $this->packer, 'Waiting on boxes');   // free text → Other
        $this->travelTo(now()->setTime(10, 25));
        app(FulfillmentRunService::class)->resume($run->id, $this->packer);

        $reasons = Livewire::actingAs($this->manager)->test(\App\Filament\Pages\FulfillmentReports::class)->instance()->pauseReasons->keyBy('label');
        $this->assertSame(1200, $reasons['Break']['seconds']);
        $this->assertSame(1, $reasons['Other']['n']);
        $this->assertSame(300, $reasons['Other']['seconds']);
    }

    public function test_reconciliation_lists_orders_with_no_package(): void
    {
        $run = $this->started();
        $service = app(FulfillmentRunService::class);
        $alpha = $run->buyers()->where('buyer_username', 'Alpha_Rips')->firstOrFail();
        $service->markPacked($run->id, $alpha->id, $this->packer);
        // An order that came in after packing started: its buyer is not on the board.
        WhatnotShowOrder::create(['show_id' => $run->show_id, 'buyer_username' => 'late_buyer', 'whatnot_order_id' => 'ORD-LATE',
            'item_name' => 'Box', 'quantity' => 1, 'total_price' => 5, 'status' => 'completed']);
        WhatnotShowOrder::create(['show_id' => $run->show_id, 'buyer_username' => 'gone', 'whatnot_order_id' => 'ORD-X',
            'item_name' => 'Box', 'quantity' => 1, 'total_price' => 5, 'status' => 'cancelled']);

        $rc = app(\App\Services\FulfillmentReconciliation::class)->forRun($run->fresh());
        $this->assertSame(5, $rc['orders']);
        $this->assertSame(2, $rc['packed']);
        $this->assertFalse($rc['ok']);
        $missing = collect($rc['missing_orders'])->keyBy('buyer');
        $this->assertEqualsCanonicalizing(['bigpullz', 'zoe_cards', 'late_buyer'], $missing->keys()->all());
        $this->assertSame('Buyer was not on the board', $missing['late_buyer']['why']);
        $this->assertCount(2, $rc['missing_shipments']);
    }

    public function test_each_buyer_gets_a_camera_window_linked_to_the_footage_lookup(): void
    {
        $this->travelTo(now()->setTime(15, 0));
        $run = $this->started();
        $this->station->forceFill(['camera_label' => 'Cam 2'])->save();
        $service = app(FulfillmentRunService::class);
        $zoe = $run->buyers()->where('buyer_username', 'zoe_cards')->firstOrFail();
        $service->selectBuyer($run->id, $zoe->id, $this->packer);
        $this->travelTo(now()->setTime(15, 3));
        $service->markPacked($run->id, $zoe->id, $this->packer);
        \App\Support\BuyerPackingWindows::flush();

        $label = \App\Support\BuyerPackingWindows::label($run->show_id, 'ZOE_cards');
        $this->assertStringContainsString(' – ', $label);
        $this->assertStringEndsWith('· Cam 2', $label);
        $this->assertNull(\App\Support\BuyerPackingWindows::label($run->show_id, 'nobody'));

        $order = WhatnotShowOrder::query()->where('show_id', $run->show_id)->where('buyer_username', 'zoe_cards')->firstOrFail();
        Livewire::withQueryParams(['tab' => 'lookup', 'q' => $order->whatnot_order_id])->actingAs($this->manager)
            ->test(\App\Filament\Pages\FulfillmentActivity::class)->assertSee('zoe_cards')->assertSee('Cam 2');
    }

    public function test_the_packing_list_shows_each_items_photo(): void
    {
        $run = $this->started($this->show(['zoe_cards' => 1]));
        $item = \App\Models\InventoryItem::create(['name' => 'Topps Chrome Hobby', 'sku' => 'TCH-1', 'image_path' => 'products/tch.webp', 'is_active' => true]);
        WhatnotShowOrder::query()->where('show_id', $run->show_id)->update(['inventory_item_id' => $item->id]);
        $buyer = $run->buyers()->firstOrFail();

        $line = app(\App\Services\FulfillmentVerificationService::class)->coverage($run->id, $buyer->id)['lines'][0];
        $this->assertSame('Topps Chrome Hobby', $line['name']);
        $this->assertStringEndsWith('products/tch.webp', $line['image']);
    }

    public function test_scanning_every_item_packs_the_buyer_and_brings_up_the_next(): void
    {
        $run = $this->started($this->show(['alpha' => 1, 'zed' => 1]));
        $box = \App\Models\InventoryItem::create(['name' => 'Hobby Box', 'sku' => 'HB-1', 'barcode' => '0001', 'is_active' => true]);
        \App\Models\InventoryItem::create(['name' => 'Blaster', 'sku' => 'BL-1', 'barcode' => '0002', 'is_active' => true]);
        WhatnotShowOrder::query()->where('show_id', $run->show_id)->update(['inventory_item_id' => $box->id, 'quantity' => 2]);
        $alpha = $run->buyers()->where('buyer_username', 'alpha')->firstOrFail();
        app(FulfillmentRunService::class)->selectBuyer($run->id, $alpha->id, $this->packer);

        $board = Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id]);
        $board->set('scanCode', '0002')->call('scan')
            ->assertSet('flash.ok', false)->assertSet('flash.text', "Wrong item: Blaster is not in A · alpha's order.")
            ->assertDispatched('vxf-scan-result', ok: false);
        $this->travel(5)->seconds();
        $board->set('scanCode', '0001')->call('scan')->assertSet('flash.text', 'Hobby Box ✓ 1 of 2')->assertDispatched('vxf-scan-result', ok: true);
        $this->assertSame('packing', $alpha->fresh()->status);
        $this->travel(5)->seconds();
        $board->set('scanCode', '0001')->call('scan');

        $this->assertSame('packed', $alpha->fresh()->status, 'The last expected item packs the buyer.');
        $this->assertStringContainsString('all items in', $board->get('flash')['text']);
        $this->assertSame($run->buyers()->where('buyer_username', 'zed')->value('id'), $run->fresh()->current_buyer_id);
    }

    public function test_the_finish_check_lists_orders_with_no_package(): void
    {
        $run = $this->started($this->show(['alpha' => 1]));
        foreach ($run->buyers as $b) app(FulfillmentRunService::class)->markPacked($run->id, $b->id, $this->packer);
        WhatnotShowOrder::create(['show_id' => $run->show_id, 'buyer_username' => 'late_buyer', 'whatnot_order_id' => 'ORD-LATE',
            'item_name' => 'Box', 'quantity' => 1, 'total_price' => 5, 'status' => 'completed']);

        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->call('openReview')
            ->assertSee('1 order with no package')->assertSee('late_buyer')->assertSee('I confirm packing for this show is complete.');
    }

    public function test_each_package_has_a_print_label_button_and_reprints_are_counted(): void
    {
        $run = $this->started($this->show(['alpha' => 1]));
        $buyer = $run->buyers()->firstOrFail();
        app(FulfillmentRunService::class)->selectBuyer($run->id, $buyer->id, $this->packer);
        $package = \App\Models\FulfillmentRunPackage::query()->where('buyer_id', $buyer->id)->firstOrFail();

        $board = Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->assertSee('No label yet')->assertDontSee('Preview label');

        Shipment::query()->whereKey($package->shipment_id)->update(['raw_payload' => json_encode(['documents' => ['label_url' => 'https://labels.whatnot.test/abc.pdf']])]);
        $board = Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->assertSee('Preview label')->assertSeeHtml("\$dispatch('vxf-label'")
            ->call('labelOpened', $package->id)
            ->assertSee('Preview / reprint');
        $this->assertSame(1, \App\Models\FulfillmentEvent::query()->where('type', 'label_print_requested')->where('package_id', $package->id)->count());

        // The label is served from this site for in-app printing, only to someone working the show.
        \Illuminate\Support\Facades\Http::fake(['labels.whatnot.test/*' => \Illuminate\Support\Facades\Http::response('%PDF-1.4 label', 200, ['Content-Type' => 'application/pdf'])]);
        \App\Http\Controllers\FulfillmentLabelController::$resolve = fn () => ['93.184.216.34'];
        $this->actingAs($this->packer)->get(route('fulfillment.label', $package->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        \App\Http\Controllers\FulfillmentLabelController::$resolve = fn () => ['127.0.0.1'];
        $this->actingAs($this->packer)->get(route('fulfillment.label', $package->id))->assertNotFound(); // never a local address
        \App\Http\Controllers\FulfillmentLabelController::$resolve = null;
        $this->actingAs(\App\Models\User::factory()->create())->get(route('fulfillment.label', $package->id))->assertNotFound();
    }

    public function test_the_tv_feed_names_the_show_that_finished(): void
    {
        $run = $this->started();
        \App\Services\FulfillmentLog::record('finished', $run->id, $this->packer->id, ['packages' => 4]);
        $finished = collect(app(\App\Http\Controllers\FulfillmentWhiteboardController::class)->payload()['activity'])->firstWhere('type', 'finished');
        $this->assertSame($run->show->title, $finished['show']);
        $this->assertSame(4, $finished['packages']);
    }

    public function test_a_station_runs_one_show_at_a_time_and_a_member_cannot_start_unassigned_work(): void
    {
        $this->started();
        try {
            $this->started($this->show(['other' => 1]));
            $this->fail('Two shows on one station.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('already packing', collect($e->errors())->flatten()->first());
        }

        $unassigned = $this->show(['someone' => 1]);
        $unassigned->fulfillmentUsers()->sync([]);
        $this->expectException(HttpException::class);
        app(FulfillmentRunService::class)->start($unassigned, FulfillmentStation::query()->skip(1)->first()->id, $this->helper);
    }

    public function test_without_shipment_records_packing_is_tracked_per_buyer_and_totals_stay_pending(): void
    {
        $run = $this->started($this->show(['a' => 1, 'b' => 1], false));
        $this->assertNull($run->expected_packages);
        $this->assertSame(0, $run->packages()->count());
        foreach ($run->buyers()->get() as $buyer) app(FulfillmentRunService::class)->markPacked($run->id, $buyer->id, $this->packer);
        app(FulfillmentRunService::class)->finish($run->id, $this->packer);
        $this->assertSame(2, $run->buyers()->where('status', 'packed')->count());
    }

    public function test_queue_sync_opens_one_record_per_ready_show_and_announces_it(): void
    {
        $show = $this->show();
        $queue = app(FulfillmentQueue::class);
        $this->assertSame(1, $queue->sync());
        $this->assertSame(0, $queue->sync());
        $run = FulfillmentRun::query()->where('show_id', $show->id)->sole();
        $this->assertSame(FulfillmentRun::READY, $run->status);
        $this->assertNotNull($run->ready_notified_at);
        $this->assertTrue($this->packer->notifications()->exists());
    }

    public function test_ready_to_pack_lists_the_newest_show_first_and_skips_shows_before_the_pack_from_date(): void
    {
        $old = $this->show(['old_buyer' => 1], true, today()->subDays(5)->toDateString());
        $mid = $this->show(['mid_buyer' => 1], true, today()->subDays(3)->toDateString());
        $new = $this->show(['new_buyer' => 1], true, today()->subDay()->toDateString());
        $queue = app(FulfillmentQueue::class);
        $this->assertSame(3, $queue->sync());
        $ids = fn () => $queue->queuePage($this->manager, 'all', 1, 10)->pluck('show_id')->all();
        $this->assertSame([$new->id, $mid->id, $old->id], $ids(), 'most recently streamed first');

        // Packers can't move the date; managers can, and older shows drop out everywhere.
        Livewire::actingAs($this->packer)->test(FulfillmentHome::class)->call('savePackFrom', today()->subDays(2)->toDateString())->assertForbidden();
        Livewire::actingAs($this->manager)->test(FulfillmentHome::class)->call('savePackFrom', today()->subDays(2)->toDateString());
        \App\Models\Setting::flushMemo();
        $this->assertSame([$new->id], $ids());
        $this->assertSame(1, Livewire::actingAs($this->manager)->test(FulfillmentHome::class)->instance()->stats['ready']);
        $later = $this->show(['later_buyer' => 1], true, today()->subDays(4)->toDateString());
        $this->assertSame(0, $queue->sync(), 'no new records for shows before the date');

        Livewire::actingAs($this->manager)->test(FulfillmentHome::class)->call('savePackFrom', '');
        \App\Models\Setting::flushMemo();
        $this->assertCount(3, $ids(), 'clearing the date brings the recent window back');
    }

    public function test_overnight_shifts_are_one_shift_into_the_next_day(): void
    {
        $id = app(FulfillmentScheduleService::class)->create($this->manager, $this->packer->id, '2026-11-10 01:00:00', '2026-11-10 05:00:00', $this->station->id, null, [], 'night');
        $shift = \App\Models\FulfillmentShift::query()->findOrFail($id);
        $this->assertSame('night', $shift->kind);

        // 7 PM – 3 AM Central entered on the page.
        Livewire::actingAs($this->manager)->test(FulfillmentActivity::class)
            ->call('newShift', '2026-11-12', $this->helper->id)
            ->set('shift.kind', 'night')->set('shift.start', '19:00')->set('shift.end', '03:00')->set('shift.station_id', (string) $this->station->id)
            ->call('saveShift')->assertHasNoErrors();
        $night = \App\Models\FulfillmentShift::query()->where('user_id', $this->helper->id)->sole();
        $this->assertTrue($night->crossesMidnight() || $night->ends_at->greaterThan($night->starts_at));
        $this->assertSame(8.0, (float) $night->starts_at->diffInHours($night->ends_at));
        $this->assertSame('night', $night->kind);
        $this->assertTrue($this->helper->notifications()->exists());
    }

    public function test_tv_feed_is_read_only_and_shows_only_whiteboard_details(): void
    {
        $run = $this->started();
        app(FulfillmentRunService::class)->selectBuyer($run->id, $run->buyers()->firstOrFail()->id, $this->packer);

        $this->actingAs($this->packer)->get(route('fulfillment.whiteboard'))->assertOk()->assertSee('Fulfillment whiteboard');
        $json = $this->actingAs($this->packer)->getJson(route('fulfillment.whiteboard.feed'))->assertOk()->json();
        $card = collect($json['stations'])->firstWhere('id', $this->station->id);
        $this->assertSame('A', $card['letter']);
        $this->assertSame('Alpha_Rips', $card['buyer']);
        $this->assertSame([
            'id', 'name', 'status', 'issue', 'show', 'stream', 'started', 'elapsed', 'ticking', 'pause_reason', 'packer', 'initials', 'letter', 'buyer', 'next',
            'buyers_done', 'buyers_total', 'done', 'total', 'unit', 'pct',
        ], array_keys($card));
        // Next in line skips the current buyer; the ticker and summary carry no pay, values or addresses.
        $this->assertSame([['letter' => 'B', 'buyer' => 'bigpullz'], ['letter' => 'Z', 'buyer' => 'zoe_cards']], $card['next']);
        $this->assertSame(['packing' => 1, 'stations' => FulfillmentStation::query()->where('active', true)->count(), 'packed_today' => 0, 'buyers_today' => 0, 'issues' => 0], $json['summary']);
        $this->assertSame('started', $json['activity'][0]['type']);
        $this->assertSame(['id', 'type', 'at', 'station', 'letter', 'buyer', 'show', 'packages', 'text'], array_keys($json['activity'][0]));
        $this->assertStringNotContainsString('total_price', json_encode($json));
        $this->actingAs($this->packer)->post(route('fulfillment.whiteboard'))->assertStatus(405);

        $outsider = User::factory()->create();
        $outsider->assignRole('streamer');
        $this->actingAs($outsider)->get(route('fulfillment.whiteboard'))->assertForbidden();
    }

    public function test_whiteboard_offers_all_stations_or_one_and_cards_open_their_station(): void
    {
        $this->started();
        $other = \App\Models\FulfillmentStation::query()->where('id', '!=', $this->station->id)->where('active', true)->firstOrFail();

        $this->actingAs($this->packer)->get(route('fulfillment.whiteboard'))->assertOk()
            ->assertSee('vxtv__station-link', false)->assertSee('All stations')->assertSee($other->name)
            ->assertSee(e(route('fulfillment.whiteboard', ['station' => $other->id, 'density' => 'comfortable'])), false);

        $single = $this->actingAs($this->packer)->get(route('fulfillment.whiteboard', ['station' => $this->station->id]))->assertOk()
            ->assertSee('Station whiteboard');
        $this->assertMatchesRegularExpression('/href="[^"]*station=' . $this->station->id . '[^"]*"\s+aria-current="page"/', $single->getContent());
        $this->actingAs($this->packer)->get(route('fulfillment.whiteboard', ['station' => 999999]))->assertNotFound();

        // The legacy whiteboard still works directly, but no station link is
        // offered by the new shared-pool home.
        Livewire::withQueryParams(['view' => 'stations'])->actingAs($this->manager)->test(FulfillmentHome::class)
            ->assertDontSee('Packing Stations')
            ->assertDontSee(route('fulfillment.whiteboard', ['station' => $this->station->id]), false);
    }

    public function test_shipment_tracking_groups_every_stored_status_and_filters_by_group(): void
    {
        $show = $this->show(['a' => 1], false);
        foreach (['pending', null, 'label_created', 'Label Created', 'in_transit', 'Out for delivery', 'shipped', 'Delivered', 'delivered', 'failed', 'Returned to sender', 'cancelled'] as $i => $status) {
            \App\Models\Shipment::create(['show_id' => $show->id, 'buyer_username' => 'b' . $i, 'status' => $status]);
        }
        $this->manager->assignRole('admin');
        $page = Livewire::actingAs($this->manager)->test(\App\Filament\Pages\ShipmentOverview::class);
        $totals = $page->instance()->dashboardData()['totals'];
        $this->assertSame(['created' => 2, 'label' => 2, 'in_transit' => 2, 'shipped' => 1, 'delivered' => 2, 'failed' => 2, 'cancelled' => 1], $totals);

        $page->set('status', 'label');
        $this->assertEqualsCanonicalizing(['b2', 'b3'], $page->instance()->dashboardData()['rows']->pluck('buyer_username')->all());
        $page->set('status', 'created');
        $this->assertEqualsCanonicalizing(['b0', 'b1'], $page->instance()->dashboardData()['rows']->pluck('buyer_username')->all());

        $stats = Livewire::actingAs($this->manager)->test(FulfillmentHome::class)->instance()->stats;
        $this->assertSame([3, 2], [$stats['in_transit'], $stats['delivered']]); // in transit includes shipped
    }

    public function test_manager_can_assign_a_ready_show_without_a_station(): void
    {
        $show = $this->show();
        $run = app(FulfillmentQueue::class)->ensureRun($show);
        $run->forceFill(['station_id' => $this->station->id])->save();
        $page = Livewire::actingAs($this->manager)->test(FulfillmentHome::class)
            ->assertDontSee('Packing Stations')->call('selectPoolTab', 'mine')
            ->set("poolAssignees.{$run->id}", $this->helper->id)
            ->call('assignPoolRun', $run->id)->assertHasNoErrors();
        $this->assertNull($run->fresh()->station_id);
        $this->assertNull($run->fresh()->started_at);
        $this->assertSame([$this->helper->id], $show->fulfillmentUsers()->pluck('users.id')->all());
        Livewire::actingAs($this->packer)->test(FulfillmentHome::class)
            ->call('assignPoolRun', $run->id)->assertForbidden();
    }

    public function test_worker_claims_a_pool_show_before_starting_its_timer(): void
    {
        $show = $this->show();
        $show->fulfillmentUsers()->sync([]);
        $run = app(FulfillmentQueue::class)->ensureRun($show);
        $page = Livewire::actingAs($this->packer)->test(FulfillmentHome::class)
            ->call('selectPoolDay', 'all')->assertSee('Claim show')->assertDontSee('Packing Stations')
            ->call('claimPoolRun', $run->id)->assertSet('poolTab', 'mine')->assertSee('Start packing');
        $this->assertSame([$this->packer->id], $show->fulfillmentUsers()->pluck('users.id')->all());
        $this->assertNull($run->fresh()->started_at);
        $this->assertSame(FulfillmentRun::READY, $run->fresh()->status);
        try {
            app(FulfillmentRunService::class)->claimReadyRun($run->id, $this->helper);
            $this->fail('A second worker must not be able to claim a reserved show.');
        } catch (ValidationException $e) {
            $this->assertSame([$this->packer->id], $show->fulfillmentUsers()->pluck('users.id')->all());
        }
        $page->call('startPoolRun', $run->id)->assertHasNoErrors();
        $this->assertSame(FulfillmentRun::PACKING, $run->fresh()->status);
        $this->assertNotNull($run->fresh()->started_at);
        $this->assertNull($run->fresh()->station_id);
        $page->call('finishPoolRun', $run->id)->assertHasNoErrors();
        $this->assertSame(FulfillmentRun::COMPLETED, $run->fresh()->status);
    }

    public function test_manager_can_assign_an_imported_upcoming_show_without_shift_times(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-21 10:00:00', \App\Support\BusinessTime::zone()));
        $show = Show::create(['title' => 'Upcoming imported show', 'show_date' => \App\Support\BusinessTime::local()->addDays(3)->toDateString(),
            'start_time' => '18:00:00', 'end_time' => '21:00:00', 'status' => 'draft', 'is_operational' => true]);
        Livewire::actingAs($this->manager)->test(FulfillmentHome::class)->call('selectPoolTab', 'upcoming')->call('goToScheduleDate', $show->show_date->toDateString())
            ->assertSee('Upcoming imported show')->assertSee('Drop worker here')->assertSee('Fulfillment team')->call('assignCalendarShow', $show->id, $this->packer->id)->assertHasNoErrors();
        $this->assertSame([$this->packer->id], $show->fulfillmentUsers()->pluck('users.id')->all());
        $this->assertFalse($show->fulfillmentRuns()->exists());
        // Workers never get the calendar: the assigned one sees the show under My Shows.
        Livewire::actingAs($this->packer)->test(FulfillmentHome::class)->call('selectPoolTab', 'mine')
            ->assertSee('Upcoming imported show');
        Livewire::actingAs($this->helper)->test(FulfillmentHome::class)->call('selectPoolTab', 'mine')
            ->assertDontSee('Upcoming imported show')->call('assignCalendarShow', $show->id, $this->helper->id)->assertForbidden();
    }

    public function test_show_schedule_defaults_to_current_business_day_and_preserves_selected_dates(): void
    {
        config(['app.display_timezone' => 'America/Chicago']);
        // Already Thursday in UTC, still Wednesday in the team's business timezone.
        $this->travelTo(\Carbon\Carbon::parse('2026-12-24 02:30:00', 'UTC'));
        foreach (['2026-12-22' => 'Tuesday assignment', '2026-12-23' => 'Wednesday assignment', '2026-12-24' => 'Thursday assignment'] as $date => $title) {
            Show::create(['title' => $title, 'show_date' => $date,
                'start_time' => '18:00:00', 'end_time' => '20:00:00', 'status' => 'draft', 'is_operational' => true]);
        }
        $page = Livewire::withQueryParams(['packing' => 'upcoming'])->actingAs($this->manager)->test(FulfillmentHome::class)
            ->assertSet('scheduleView', 'day')->assertSee('Daily show schedule')->assertSee('Wednesday, Dec 23, 2026')
            ->assertSee('Wednesday assignment')->assertDontSee('Tuesday assignment')->assertDontSee('Thursday assignment')
            ->call('moveScheduleDay', -1)->assertSee('Tuesday assignment')->assertDontSee('Wednesday assignment')
            ->call('goToScheduleDate', '2026-12-24')->assertSee('Thursday assignment')->assertDontSee('Tuesday assignment')
            ->call('setScheduleView', 'week')->assertSee('Tuesday assignment')->assertSee('Wednesday assignment')->assertSee('Thursday assignment')
            ->call('setScheduleView', 'day')->assertSee('Thursday assignment')->assertDontSee('Tuesday assignment')
            ->call('resetScheduleWeek')->assertSet('scheduleDate', '')->assertSee('Wednesday assignment')->assertDontSee('Thursday assignment');
        $this->assertSame('2026-12-23', $page->instance()->scheduleStart->toDateString());
        Livewire::withQueryParams(['packing' => 'upcoming', 'scheduleDate' => '2026-12-22'])->actingAs($this->manager)->test(FulfillmentHome::class)
            ->assertSee('Tuesday assignment')->assertDontSee('Wednesday assignment');
        Livewire::withQueryParams(['packing' => 'upcoming', 'scheduleDate' => '2026-02-30', 'scheduleView' => 'bad'])->actingAs($this->manager)->test(FulfillmentHome::class)
            ->assertSet('scheduleView', 'day')->assertSee('Wednesday assignment')->assertDontSee('Tuesday assignment');
        $this->actingAs($this->manager)->get(FulfillmentHome::getUrl(['packing' => 'upcoming']))
            ->assertOk()->assertSee('Wednesday assignment')->assertDontSee('Tuesday assignment');
    }

    public function test_show_schedule_week_navigation_and_calendar_reassignment(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-21 10:00:00', \App\Support\BusinessTime::zone()));
        $make = fn ($title, $date) => Show::create(['title' => $title, 'show_date' => $date,
            'start_time' => '18:00:00', 'end_time' => '20:00:00', 'status' => 'draft', 'is_operational' => true]);
        $show = $make('This week cards', '2026-12-23');
        $next = $make('Next week cards', '2026-12-29');
        $page = Livewire::actingAs($this->manager)->test(FulfillmentHome::class)
            ->call('selectPoolTab', 'upcoming')->call('setScheduleView', 'week')->assertSee('This week cards')->assertDontSee('Next week cards')
            ->call('moveScheduleWeek', 1)->assertSee('Next week cards')->assertDontSee('This week cards')
            ->call('resetScheduleWeek')->assertSee('This week cards')
            ->call('setScheduleView', 'agenda')->assertSet('scheduleView', 'agenda')
            ->call('assignCalendarShow', $show->id, $this->packer->id)->assertHasNoErrors();
        $this->assertSame([$this->packer->id], $show->fulfillmentUsers()->pluck('users.id')->all());
        $page->call('assignCalendarShow', $show->id, $this->helper->id)->assertHasNoErrors();
        $this->assertSame([$this->helper->id], $show->fulfillmentUsers()->pluck('users.id')->all());
        $page->call('setScheduleCoverage', 'unassigned')->assertDontSee('This week cards')
            ->call('setScheduleCoverage', 'assigned')->assertSee('This week cards')
            ->call('assignCalendarShow', $show->id)->assertHasNoErrors()->assertDontSee('This week cards');
        $this->assertFalse($show->fulfillmentUsers()->exists());
        $this->assertFalse($show->fulfillmentRuns()->exists());
    }

    public function test_calendar_can_assign_a_ready_run_without_starting_it(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-23 10:00:00', \App\Support\BusinessTime::zone()));
        $show = $this->show(date: '2026-12-22');
        $show->fulfillmentUsers()->sync([]);
        $run = app(FulfillmentQueue::class)->ensureRun($show);
        Livewire::actingAs($this->manager)->test(FulfillmentHome::class)
            ->call('selectPoolTab', 'upcoming')->call('goToScheduleDate', '2026-12-22')->assertSee('Ready · Needs worker')
            ->call('assignCalendarShow', $show->id, $this->helper->id)->assertHasNoErrors();
        $this->assertSame([$this->helper->id], $show->fulfillmentUsers()->pluck('users.id')->all());
        $this->assertNull($run->fresh()->started_at);
        $this->assertNull($run->fresh()->station_id);
        $this->assertSame(FulfillmentRun::READY, $run->fresh()->status);
    }

    public function test_station_board_offers_light_and_dark_and_shows_real_order_numbers(): void
    {
        $run = $this->started();
        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->assertSee('vxf-board', false)->assertDontSee('vxf-dark', false)
            ->assertSee('Switch to light', false)->assertSee('Switch to dark', false)
            ->assertSee('Order ORD-' . $run->show_id . '-')
            ->assertDontSee('1 items');
    }

    public function test_long_lists_are_paged_and_the_buyer_page_follows_the_current_buyer(): void
    {
        $buyers = [];
        foreach (range(1, 19) as $i) $buyers['buyer' . str_pad((string) $i, 2, '0', STR_PAD_LEFT)] = 1;
        $run = $this->started($this->show($buyers));
        $board = Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id]);
        $board->assertSee('buyer01')->assertDontSee('buyer09')->assertSee('Page 1 of 3');
        $tenth = $run->buyers()->where('buyer_username', 'buyer10')->firstOrFail();
        $board->call('selectBuyer', $tenth->id)->assertSee('buyer10')->assertDontSee('buyer02')->assertSee('Page 2 of 3');
        $board->call('setBuyerPage', 3)->assertSee('buyer19')->assertDontSee('buyer11');
        $board->set('buyerSearch', 'buyer02')->assertSee('buyer02')->assertDontSee('Page 1 of');

        foreach (range(1, 6) as $i) { $s = $this->show(['q' . $i => 1]); $s->update(['title' => 'Queue show ' . $i]); }
        app(FulfillmentQueue::class)->sync();
        $home = Livewire::actingAs($this->manager)->test(FulfillmentHome::class);
        $this->assertSame(5, $home->instance()->queue->count());
        $this->assertSame(7, $home->instance()->queueTotal);
        $this->assertGreaterThan(1, $home->instance()->queuePageCount());
        $home->call('setQueuePage', 2);
        $this->assertSame(2, $home->get('queuePage'));
        $home->call('setQueuePage', 99);
        $this->assertSame($home->instance()->queuePageCount(), $home->get('queuePage'));
    }

    public function test_reports_count_packing_per_packer_and_export_the_digital_pay_sheet(): void
    {
        $run = $this->started($this->show(['ann' => 1, 'bob' => 2, 'cid' => 1]), $this->manager);
        DB::table('fulfillment_run_packers')->insertOrIgnore(['run_id' => $run->id, 'user_id' => $this->helper->id]);
        $buyers = $run->buyers()->orderBy('letter')->get();
        $svc = app(FulfillmentRunService::class);
        $svc->markPacked($run->id, $buyers[0]->id, $this->packer);
        $svc->markPacked($run->id, $buyers[1]->id, $this->packer);
        $svc->markPacked($run->id, $buyers[2]->id, $this->helper);
        $svc->finish($run->id, $this->packer);

        $page = Livewire::actingAs($this->manager)->test(\App\Filament\Pages\FulfillmentReports::class)->assertOk()
            ->assertSee('Packer summary')->assertSee('Show completion records')->assertSee('Packages packed per day');
        $k = $page->instance()->kpis;
        $this->assertSame([4, 3, 1], [$k['packages'], $k['buyers'], $k['shows']]);
        $rows = $page->instance()->packers->keyBy(fn ($r) => $r['user']->id);
        $this->assertSame(3, $rows[$this->packer->id]['packages']);
        $this->assertSame(1, $rows[$this->helper->id]['packages']);
        $this->assertSame(1, $rows[$this->packer->id]['shows']);
        $this->assertSame(4, collect($page->instance()->daily)->sum('count'));

        $page->call('exportPackers')->assertFileDownloaded();
        $page->call('exportShows')->assertFileDownloaded();

        // A packer is sent to My packing report, which shows only their own numbers.
        Livewire::actingAs($this->helper)->test(\App\Filament\Pages\FulfillmentReports::class)
            ->assertRedirect(\App\Filament\Pages\FulfillmentMyReport::getUrl());
        $mine = Livewire::actingAs($this->helper)->test(\App\Filament\Pages\FulfillmentMyReport::class)->assertOk()->assertSee('My Packing Report');
        $this->assertSame(1, $mine->instance()->totals['packages']);
        $this->assertSame(1, $mine->instance()->totals['buyers']);

        // Periods and custom ranges.
        $page->set('period', 'custom')->set('from', now()->subDays(40)->toDateString())->set('until', now()->subDays(30)->toDateString());
        $this->assertSame(0, $page->instance()->kpis['packages']);
        $this->assertCount(11, $page->instance()->daily);
        $page->set('period', 'nonsense');
        $this->assertSame('7', $page->get('period'));

        $outsider = User::factory()->create();
        $this->actingAs($outsider)->get(\App\Filament\Pages\FulfillmentReports::getUrl())->assertForbidden();
    }

    public function test_a_packer_finishes_their_show_from_the_same_screen(): void
    {
        $run = $this->started();
        $page = Livewire::actingAs($this->packer)->test(FulfillmentHome::class)->assertOk()
            ->assertSee('Done packing')->assertSee('Big Giveys Top Hit Tuesday')->assertDontSee('Ready for sign-off');
        $this->assertSame($run->id, $page->instance()->myWork['current']->id);
        // Resuming opens the packing details, but completing never requires that detour.
        $page->assertSee('Resume packing')->assertSee('station?run='.$run->id, false)
            ->call('finishPoolRun', $run->id)->assertHasNoErrors();
        $this->assertSame(FulfillmentRun::COMPLETED, $run->fresh()->status);
    }

    public function test_the_manager_sees_what_needs_them_now(): void
    {
        $run = $this->started();
        $run->forceFill(['status' => FulfillmentRun::PAUSED, 'paused_at' => now()->subMinutes(45)])->save();
        $page = Livewire::actingAs($this->manager)->test(FulfillmentHome::class)->assertOk()->assertSee('Being packed')->assertSee('Paused');
        $kinds = collect($page->instance()->needsYou)->pluck('title')->implode(' | ');
        $this->assertStringContainsString('paused 45 min', $kinds);
    }

    public function test_pages_render_for_a_manager_and_a_member(): void
    {
        $run = $this->started();
        foreach ([$this->manager, $this->packer] as $user) {
            Livewire::actingAs($user)->test(FulfillmentHome::class)->call('selectPoolTab', 'mine')->assertOk()->assertSee('Big Giveys Top Hit Tuesday');
            Livewire::actingAs($user)->test(FulfillmentStationBoard::class, ['runId' => $run->id])->assertOk()->assertSee('Alpha_Rips');
            foreach (array_keys(FulfillmentActivity::TABS) as $tab) {
                Livewire::actingAs($user)->test(FulfillmentActivity::class)->set('tab', $tab)->assertOk();
            }
        }
        Livewire::actingAs($this->manager)->test(FulfillmentActivity::class, ['runId' => $run->id])->assertOk()->assertSee('Show log');
    }

    public function test_station_board_packs_buyer_by_buyer_and_moves_to_the_next_letter(): void
    {
        $run = $this->started();
        $page = Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id]);
        $page->call('selectBuyer', $run->buyers()->where('letter', 'B')->value('id'))->call('packNext');
        $this->assertSame('packed', $run->buyers()->where('letter', 'B')->value('status'));
        $this->assertNotNull($run->fresh()->current_buyer_id);
        $this->assertNotSame($run->buyers()->where('letter', 'B')->value('id'), $run->fresh()->current_buyer_id);
    }

    public function test_navigation_does_not_pack_and_explicit_pack_next_completes_each_buyer(): void
    {
        $run = $this->started();
        $page = Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id]);
        $alpha = $run->buyers()->where('buyer_username', 'Alpha_Rips')->firstOrFail();
        $page->call('selectBuyer', $alpha->id)->call('packNext');
        $this->assertSame('packed', $alpha->fresh()->status, 'one tap packs every package of the buyer');
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('fulfillment_run_packages')->where('buyer_id', $alpha->id)->where('status', '!=', 'packed')->count());

        // Prev never packs.
        $packed = $run->buyers()->where('status', 'packed')->count();
        $page->call('step', -1);
        $this->assertSame($packed, $run->buyers()->where('status', 'packed')->count());

        // Next only navigates; it must never confirm unfinished work.
        $page->call('step', 1);
        $this->assertSame($packed, $run->buyers()->where('status', 'packed')->count());

        // The explicit action completes the buyer and advances to pending work.
        foreach ($run->buyers()->where('status', '!=', 'packed')->get() as $buyer) {
            $page->call('selectBuyer', $buyer->id)->call('packNext');
        }
        $this->assertSame(0, $run->buyers()->where('status', '!=', 'packed')->count());
        $this->assertSame((int) $run->fresh()->expected_packages, (int) $run->fresh()->completed_packages);
    }

    public function test_footage_lookup_finds_where_and_when_an_order_was_packed(): void
    {
        $run = $this->started();
        $buyer = $run->buyers()->firstOrFail();
        app(FulfillmentRunService::class)->markPacked($run->id, $buyer->id, $this->packer);
        $orderId = $buyer->order_ids[0];

        $results = Livewire::actingAs($this->manager)->test(FulfillmentActivity::class)->set('tab', 'lookup')->set('lookup', $orderId)->instance()->lookupResults;
        $this->assertSame([$buyer->id], $results->pluck('id')->all());
        $this->assertNotNull($results->first()->packed_at);
    }

    public function test_events_are_append_only(): void
    {
        $run = $this->started();
        $event = FulfillmentEvent::query()->where('run_id', $run->id)->firstOrFail();
        $this->expectException(\LogicException::class);
        $event->update(['type' => 'tampered']);
    }

    public function test_assigning_notifies_newly_assigned_people_and_managers_only_assign(): void
    {
        $show = $this->show();
        app(FulfillmentRunService::class)->assign($show, [$this->packer->id, $this->helper->id], $this->manager, $this->station->id);
        $this->assertTrue($this->helper->notifications()->exists());
        $this->assertSame($this->station->id, FulfillmentRun::query()->where('show_id', $show->id)->value('station_id'));

        $this->expectException(HttpException::class);
        app(FulfillmentRunService::class)->assign($show, [$this->helper->id], $this->packer);
    }

    public function test_the_shipping_desk_lists_buyers_with_their_printable_labels(): void
    {
        $show = $this->show(['zoe_cards' => 1, 'bigpullz' => 1]);
        Shipment::query()->where('show_id', $show->id)->where('buyer_username', 'zoe_cards')
            ->update(['raw_payload' => json_encode(['documents' => ['label_url' => 'https://labels.example.com/zoe.pdf']]), 'tracking_number' => '9400111']);
        $this->actingAs($this->manager);

        $this->get(\App\Filament\Resources\FulfillmentResource::getUrl('shipping', ['record' => $show->id]))->assertOk()
            ->assertSee('zoe_cards')->assertSee('bigpullz')->assertSee('Include this shipment in label batch')
            // Labels are served through the app's label proxy, never the raw Whatnot link.
            ->assertSee(route('fulfillment.shipment-label', ['shipment' => Shipment::query()->where('buyer_username', 'zoe_cards')->value('id')]), false)
            ->assertDontSee('https://labels.example.com/zoe.pdf', false)->assertSee('9400111');
    }
}

