<?php

namespace Tests\Feature\Fulfillment;

use App\Filament\Pages\FulfillmentStationBoard;
use App\Filament\Resources\FulfillmentResource;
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
use App\Services\FulfillmentQueue;
use App\Services\FulfillmentRunService;
use App\Support\AdminModules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A packer opens a ready show and presses Start Packing: no station to pick
 * first, the packing clock starts, and payroll sees the same run it always
 * did. The show's Labels tab opens as soon as the show is released for
 * packing, without waiting for the report to be approved.
 */
class PackingWithoutStationTest extends TestCase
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

    /** A show released for packing: the report is submitted (not approved) and a ready run is open. */
    private function released(?array $packers = null, bool $approved = false): FulfillmentRun
    {
        $show = Show::create(['title' => 'Mojo Break Football Frenzy', 'show_date' => today()->subDay()->toDateString(), 'status' => 'reconciled', 'is_operational' => true]);
        $streamer = Streamer::create(['name' => 'Taylor', 'status' => 'active']);
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);
        $log = StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id,
            'status' => $approved ? 'admin_approved' : 'streamer_reviewed', 'approval_status' => $approved ? 'approved' : 'pending',
            'submitted_at' => now()->subHour(), 'streamer_reviewed_at' => now()->subHour()]);
        StreamerLogItem::create(['streamer_log_entry_id' => $log->id, 'item_name' => 'Pack', 'quantity' => 1, 'packed_quantity' => 0, 'unit_cost' => 1,
            'disposition' => 'sold', 'fulfillment_status' => StreamerLogItem::FULFILLMENT_PENDING]);
        foreach (['zoe_cards', 'alpha_rips'] as $n => $buyer) {
            $order = WhatnotShowOrder::create(['show_id' => $show->id, 'buyer_username' => $buyer, 'whatnot_order_id' => 'ORD-' . $show->id . '-' . $n,
                'item_name' => 'Pack', 'quantity' => 1, 'total_price' => 5, 'status' => 'completed', 'show_date' => $show->show_date]);
            Shipment::create(['show_id' => $show->id, 'whatnot_order_id' => $order->id, 'buyer_username' => $buyer, 'item_count' => 1, 'status' => 'label_created']);
        }
        $show->fulfillmentUsers()->sync($packers ?? [$this->packer->id]);
        $show->forceFill(['fulfillment_ended_at' => now()])->save();

        return app(FulfillmentQueue::class)->ensureRun($show->fresh(), $this->manager->id);
    }

    public function test_a_packer_presses_start_packing_without_choosing_a_station_and_the_clock_starts(): void
    {
        $this->travelTo(now()->setTime(14, 5));
        $run = $this->released();

        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->assertSee('Start Packing')
            ->assertDontSee('Choose your station')
            ->assertDontSee('Station (optional)')
            ->call('startPacking')
            ->assertHasNoErrors()
            ->assertSee('Active packing time');

        $run->refresh();
        $this->assertSame(FulfillmentRun::PACKING, $run->status);
        $this->assertNull($run->station_occupied_id);
        $this->assertEquals(now()->toDateTimeString(), $run->started_at->toDateTimeString());
        $this->assertSame([$this->packer->id], $run->packers()->pluck('users.id')->all());
        $this->assertSame(['ready', 'started', 'buyers_loaded'], FulfillmentEvent::query()->where('run_id', $run->id)->orderBy('id')->pluck('type')->all());

        // The clock is the same packing clock as before: pauses are left out, finishing stops it.
        $service = app(FulfillmentRunService::class);
        $this->travel(10)->minutes();
        $service->pause($run->id, $this->packer, 'break');
        $this->travel(5)->minutes();
        $service->resume($run->id, $this->packer);
        $this->travel(5)->minutes();
        $service->confirmDone($run->id, $this->packer);
        $run->refresh();
        $this->assertSame(FulfillmentRun::COMPLETED, $run->status);
        $this->assertSame(900, $run->activeSeconds());
    }

    public function test_a_station_the_manager_put_the_show_on_is_used_when_the_packer_starts(): void
    {
        $run = $this->released();
        $station = FulfillmentStation::query()->where('active', true)->orderBy('sort')->skip(1)->firstOrFail();
        $run->forceFill(['station_id' => $station->id])->save();

        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->call('startPacking')->assertHasNoErrors()->assertSee($station->name);

        $this->assertSame($station->id, $run->fresh()->station_occupied_id);
    }

    public function test_a_packer_cannot_pick_a_station_through_the_address_bar_but_a_manager_still_can(): void
    {
        $stations = FulfillmentStation::query()->where('active', true)->orderBy('sort')->orderBy('id')->get();
        $run = $this->released();
        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->set('stationId', $stations[2]->id)->call('startPacking')->assertHasNoErrors();
        $this->assertNull($run->fresh()->station_occupied_id);

        $other = $this->released();
        Livewire::actingAs($this->manager)->test(FulfillmentStationBoard::class, ['runId' => $other->id])
            ->assertSee('Station (optional)')
            ->set('stationId', $stations[2]->id)->call('startPacking')->assertHasNoErrors();
        $this->assertSame($stations[2]->id, $other->fresh()->station_occupied_id);
    }

    public function test_a_show_shared_by_two_packers_gets_a_free_station_on_its_own(): void
    {
        $stations = FulfillmentStation::query()->where('active', true)->orderBy('sort')->orderBy('id')->get();
        // Station 1 is busy with another show.
        $busy = $this->released([$this->helper->id]);
        app(FulfillmentRunService::class)->start($busy->show, $stations[0]->id, $this->helper);

        $run = $this->released([$this->packer->id, $this->helper->id]);
        Livewire::actingAs($this->packer)->test(FulfillmentStationBoard::class, ['runId' => $run->id])
            ->call('startPacking')->assertHasNoErrors();

        $run->refresh();
        $this->assertSame(FulfillmentRun::PACKING, $run->status);
        $this->assertSame($stations[1]->id, $run->station_occupied_id);
        $this->assertEqualsCanonicalizing([$this->packer->id, $this->helper->id], $run->packers()->pluck('users.id')->all());
    }

    public function test_a_shared_show_goes_back_to_the_packers_last_station_when_it_is_free(): void
    {
        $stations = FulfillmentStation::query()->where('active', true)->orderBy('sort')->orderBy('id')->get();
        $service = app(FulfillmentRunService::class);
        $earlier = $this->released();
        $service->start($earlier->show, $stations[3]->id, $this->packer);
        $service->confirmDone($earlier->id, $this->packer);

        $run = $this->released([$this->packer->id, $this->helper->id]);
        $this->assertSame($stations[3]->id, $service->stationForStart($run, $this->packer));
    }

    public function test_the_labels_tab_opens_once_the_show_is_released_without_an_approved_report(): void
    {
        $run = $this->released();
        $url = FulfillmentResource::getUrl('shipping', ['record' => $run->show_id]);

        // The tab on the show's workspace points at the Labels page...
        $this->actingAs($this->manager);
        $this->get(FulfillmentResource::getUrl('view', ['record' => $run->show_id]))->assertOk()->assertSee($url, false);
        // ...and that page opens for a manager and for the assigned packer, ready or packing.
        $this->get($url)->assertOk()->assertSee('zoe_cards');
        $this->actingAs($this->packer)->get($url)->assertOk()->assertSee('alpha_rips');
        app(FulfillmentRunService::class)->start($run->show, null, $this->packer);
        $this->actingAs($this->packer)->get($url)->assertOk();

        // Someone not on the show still cannot open it.
        $this->actingAs($this->helper)->get($url)->assertNotFound();
    }

    public function test_a_show_not_yet_released_has_no_labels_page(): void
    {
        $run = $this->released();
        $run->forceFill(['status' => FulfillmentRun::CANCELLED])->save();
        $this->actingAs($this->manager)
            ->get(FulfillmentResource::getUrl('shipping', ['record' => $run->show_id]))->assertNotFound();
    }

    public function test_open_station_board_opens_a_show_released_without_an_approved_report(): void
    {
        $run = $this->released();
        $url = FulfillmentResource::getUrl('station', ['record' => $run->show_id]);
        $board = FulfillmentStationBoard::getUrl(['run' => $run->id]);

        // The show's workspace offers the button...
        $this->actingAs($this->manager);
        $this->get(FulfillmentResource::getUrl('view', ['record' => $run->show_id]))->assertOk()->assertSee($url, false);
        // ...and it goes to the show's run on the station board, for a manager and the assigned packer.
        $this->get($url)->assertRedirect($board);
        $this->actingAs($this->packer)->get($url)->assertRedirect($board);
        app(FulfillmentRunService::class)->start($run->show, null, $this->packer);
        $this->actingAs($this->packer)->get($url)->assertRedirect($board);
        $this->assertSame(1, FulfillmentRun::query()->where('show_id', $run->show_id)->count(), 'no second run is opened');

        // Someone not on the show still cannot open it.
        $this->actingAs($this->helper)->get($url)->assertNotFound();
    }

    public function test_team_schedule_opens_the_upcoming_assignments_tab_instead_of_bouncing_home(): void
    {
        $run = $this->released();
        $upcoming = \App\Filament\Pages\FulfillmentHome::getUrl(['packing' => 'upcoming']);
        $this->assertStringContainsString('packing=upcoming', $upcoming);

        $this->actingAs($this->manager)->get(FulfillmentResource::getUrl('view', ['record' => $run->show_id]))
            ->assertOk()->assertSee($upcoming, false);

        // A show the packer is assigned to before it airs is listed on that tab.
        $later = Show::create(['title' => 'Saturday Night Mega Break', 'show_date' => today()->addDays(2)->toDateString(), 'status' => 'draft', 'is_operational' => true]);
        $later->fulfillmentUsers()->sync([$this->packer->id]);
        Livewire::withQueryParams(['packing' => 'upcoming'])->actingAs($this->packer)->test(\App\Filament\Pages\FulfillmentHome::class)
            ->assertSet('poolTab', 'upcoming')->assertSee('Saturday Night Mega Break')->assertSee('Waiting for show to end');
    }

    public function test_shared_pool_respects_cutoff_without_losing_returned_packing_work(): void
    {
        $old = $this->released([]);
        $recent = $this->released([]);
        $returned = $this->released([]);

        $old->show->forceFill(['show_date' => today()->subDays(5)->toDateString()])->save();
        $returned->show->forceFill(['show_date' => today()->subDays(5)->toDateString()])->save();

        $service = app(FulfillmentRunService::class);
        $service->start($returned->show, null, $this->packer);
        $service->returnToPool($returned->id, $this->packer);

        Setting::set('fulfillment_pack_from', today()->subDays(2)->toDateString());
        Setting::flushMemo();

        $page = Livewire::actingAs($this->manager)->test(\App\Filament\Pages\FulfillmentHome::class)
            ->call('selectPoolTab', 'ready');
        $this->assertEqualsCanonicalizing([$recent->id, $returned->id], $page->instance()->poolRows->pluck('id')->all());

        // A stale cached ready row cannot be newly claimed or assigned.
        Livewire::actingAs($this->packer)->test(\App\Filament\Pages\FulfillmentHome::class)
            ->call('claimPoolRun', $old->id)->assertStatus(422);
        Livewire::actingAs($this->manager)->test(\App\Filament\Pages\FulfillmentHome::class)
            ->set('poolAssignees.'.$old->id, $this->helper->id)
            ->call('assignPoolRun', $old->id)->assertStatus(422);
        $this->assertNull($old->fresh()->started_at);
        $this->assertFalse($old->show->fulfillmentUsers()->exists());

        // The returning worker's clock and history are not discarded.
        $started = $returned->fresh()->started_at;
        Livewire::actingAs($this->helper)->test(\App\Filament\Pages\FulfillmentHome::class)
            ->call('claimPoolRun', $returned->id)->assertHasNoErrors();
        $this->assertSame(FulfillmentRun::PACKING, $returned->fresh()->status);
        $this->assertTrue($started->equalTo($returned->fresh()->started_at));
        $this->assertEqualsCanonicalizing([$this->packer->id, $this->helper->id], $returned->packers()->pluck('users.id')->all());
    }

    public function test_a_show_not_yet_released_has_no_station_board(): void
    {
        $run = $this->released();
        $run->forceFill(['status' => FulfillmentRun::CANCELLED])->save();
        $this->actingAs($this->manager)
            ->get(FulfillmentResource::getUrl('station', ['record' => $run->show_id]))->assertNotFound();
    }
}
