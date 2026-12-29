<?php

namespace Tests\Feature\Shows;

use App\Filament\Pages\EndOfStreamForm;
use App\Filament\Pages\Shows;
use App\Filament\Pages\StreamerHub;
use App\Livewire\StreamerHome;
use App\Models\FulfillmentRun;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WhatnotChannel;
use App\Notifications\VortexAlert;
use App\Services\FulfillmentQueue;
use App\Services\ShowFulfillmentCompletion;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * A show reaches packing when it is over: when its streamer files the report,
 * or when someone allowed to ends it by hand. Either way it is released once,
 * fulfillment hears about it once (after the save commits), and the financial
 * approval of the report stays a separate step.
 */
class ShowFulfillmentReleaseTest extends TestCase
{
    use RefreshDatabase;

    private WhatnotChannel $channel;
    private User $streamerUser;
    private Streamer $streamer;
    private User $otherStreamerUser;
    private User $worker;
    private Show $show;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->enableAdminModules();
        foreach (['admin', 'streamer', 'fulfillment', 'fulfillment_admin', User::SHOW_SUPERVISOR_ROLE] as $role) Role::findOrCreate($role, 'web');
        config(['app.owner_email' => 'owner@vortex.test']);

        // 2:00 PM in the team's time zone; the show runs noon to 3 PM, so it is live.
        $this->travelTo(Carbon::parse(BusinessTime::local()->toDateString() . ' 14:00:00', BusinessTime::zone()));

        $this->channel = WhatnotChannel::create(['name' => 'Vortex Breaks', 'status' => 'active']);
        [$this->streamerUser, $this->streamer] = $this->streamer('jason@vortex.test', 'Jason');
        [$this->otherStreamerUser] = $this->streamer('tyler@vortex.test', 'Tyler');

        $this->worker = User::factory()->create(['name' => 'Dennis Packer']);
        $this->worker->assignRole('fulfillment');
        $this->worker->streamer()->firstOrFail()->update(['status' => 'active']);

        $this->show = $this->makeShow('Vortex Breaks — Evening Show', '12:00:00', '15:00:00');

        Notification::fake();
    }

    public function test_checklist_bulk_selection_requires_every_distinct_real_task(): void
    {
        $keys = array_keys(\App\Support\EndOfStreamChecklist::ITEMS);
        \App\Support\EndOfStreamChecklist::assertSelectedKeysComplete($keys);
        $this->assertCount(7, $keys);

        foreach ([[], array_slice($keys, 0, 6), [...array_slice($keys, 0, 6), $keys[0]], [...array_slice($keys, 0, 6), 'not-a-task']] as $invalid) {
            try {
                \App\Support\EndOfStreamChecklist::assertSelectedKeysComplete($invalid);
                $this->fail('Incomplete selection was accepted');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('submissionChecklist.sanitize', $e->errors());
            }
        }
    }

    /** @return array{0: User, 1: Streamer} */
    private function streamer(string $email, string $name): array
    {
        $user = User::factory()->create(['email' => $email, 'name' => $name]);
        $user->assignRole('streamer');
        $streamer = Streamer::updateOrCreate(['user_id' => $user->id], [
            'name' => $name, 'email' => $email, 'status' => 'active', 'whatnot_channel_id' => $this->channel->id,
            'payout_type' => 'flat_rate', 'flat_rate' => 100,
        ]);

        return [$user->fresh(), $streamer];
    }

    private function makeShow(string $title, ?string $start, ?string $end, ?string $date = null): Show
    {
        $show = Show::create([
            'whatnot_channel_id' => $this->channel->id, 'title' => $title,
            'show_date' => $date ?? BusinessTime::local()->toDateString(),
            'start_time' => $start, 'end_time' => $end, 'status' => 'reconciled', 'is_operational' => true,
            'ai_streamer_suggestion' => [],
        ]);
        $show->streamers()->attach($this->streamer->id, ['is_primary' => true]);

        return $show->fresh();
    }

    private function report(?Show $show = null): StreamerLogEntry
    {
        return StreamerLogEntry::create(['show_id' => ($show ?? $this->show)->id, 'streamer_id' => $this->streamer->id, 'status' => 'pending']);
    }

    private function user(string $role, ?string $email = null): User
    {
        $user = User::factory()->create($email ? ['email' => $email] : []);
        if ($role !== '') $user->assignRole($role);

        return $user->fresh();
    }

    private function supervisor(): User
    {
        [$user] = $this->streamer('sam@vortex.test', 'Sam');
        $user->assignRole(User::SHOW_SUPERVISOR_ROLE);

        return $user->fresh();
    }

    private function assertReleasedOnce(Show $show): void
    {
        $show = $show->fresh();
        $this->assertNotNull($show->fulfillment_ended_at, 'the show is marked finished');
        $this->assertSame(1, FulfillmentRun::query()->where('show_id', $show->id)->count(), 'exactly one packing job');
        $this->assertSame(FulfillmentRun::READY, $show->fulfillmentRuns()->sole()->status);
        Notification::assertSentToTimes($this->worker, VortexAlert::class, 1);
        Notification::assertSentTo($this->worker, VortexAlert::class, fn (VortexAlert $alert) => $alert->title === 'Ready to pack: ' . $show->title);
    }

    private function assertNotReleased(Show $show): void
    {
        $this->assertNull($show->fresh()->fulfillment_ended_at);
        $this->assertFalse(FulfillmentRun::query()->where('show_id', $show->id)->exists());
        Notification::assertNotSentTo($this->worker, VortexAlert::class);
    }

    // ── Submitting the report ────────────────────────────────────────────────

    public function test_submitting_the_report_releases_the_show_without_waiting_for_financial_approval(): void
    {
        $this->actingAs($this->streamerUser);
        $entry = $this->report();

        $entry->submitReport();

        $this->assertReleasedOnce($this->show);
        $show = $this->show->fresh();
        $this->assertSame($this->streamerUser->id, (int) $show->fulfillment_ended_by);

        // The financial review is untouched: still waiting on an admin.
        $entry->refresh();
        $this->assertSame('pending_approval', $entry->approval_status);
        $this->assertNotSame('admin_approved', $entry->status);

        // ...and packing does not wait for it.
        $this->assertTrue(app(FulfillmentQueue::class)->readyShowsQuery()->whereKey($show->id)->exists());
        $this->assertTrue(app(FulfillmentQueue::class)->queueQuery($this->user('fulfillment_admin'))->where('shows.id', $show->id)->exists());
    }

    public function test_submitting_through_the_end_of_stream_form_releases_the_show(): void
    {
        $this->report();

        Livewire::actingAs($this->streamerUser)
            ->test(EndOfStreamForm::class)
            ->call('selectShow', (string) $this->show->id)
            ->set('hoursStreamed', '3')
            ->call('openSubmissionChecklist')
            ->assertDispatched('open-modal', id: 'end-of-stream-checklist')
            ->call('submit')
            ->assertHasErrors(['submissionChecklist.restock', 'submissionChecklist.sanitize'])
            ->set('submissionChecklist', array_fill_keys(array_keys(\App\Support\EndOfStreamChecklist::ITEMS), true))
            ->set('submissionChecklist.sanitize', false)
            ->call('submit')
            ->assertHasErrors(['submissionChecklist.sanitize']);
        $this->assertNull(StreamerLogEntry::where('show_id', $this->show->id)->value('submitted_at'));

        Livewire::actingAs($this->streamerUser)
            ->test(EndOfStreamForm::class)
            ->call('selectShow', (string) $this->show->id)
            ->set('hoursStreamed', '3')
            ->set('submissionChecklist', array_fill_keys(array_keys(\App\Support\EndOfStreamChecklist::ITEMS), true))
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertNotNull(StreamerLogEntry::where('show_id', $this->show->id)->value('submitted_at'));
        $this->assertReleasedOnce($this->show);
    }

    public function test_saving_a_draft_does_not_end_the_show(): void
    {
        $this->report();

        Livewire::actingAs($this->streamerUser)
            ->test(EndOfStreamForm::class)
            ->call('selectShow', (string) $this->show->id)
            ->set('hoursStreamed', '2.5')
            ->call('saveDetails')
            ->call('goToStep', 2)
            ->call('goToStep', 3);

        $this->assertNull(StreamerLogEntry::where('show_id', $this->show->id)->value('submitted_at'));
        $this->assertNotReleased($this->show);
    }

    public function test_resubmitting_the_report_does_not_create_a_second_packing_job(): void
    {
        $this->actingAs($this->streamerUser);
        $entry = $this->report();
        $entry->submitReport();

        // Sent back for changes and filed again.
        $entry->refresh()->update(['status' => 'changes_requested']);
        $entry->refresh()->submitReport();
        $entry->refresh()->submitReport();

        $this->assertReleasedOnce($this->show);
    }

    public function test_ending_by_hand_then_filing_the_report_releases_only_once(): void
    {
        Livewire::actingAs($this->streamerUser)->test(StreamerHome::class)
            ->call('endShow', $this->show->id)
            ->assertOk();
        $this->assertReleasedOnce($this->show);
        $endedAt = $this->show->fresh()->fulfillment_ended_at;

        $this->actingAs($this->streamerUser);
        $this->report()->submitReport();

        $this->assertReleasedOnce($this->show);
        $this->assertTrue($endedAt->equalTo($this->show->fresh()->fulfillment_ended_at), 'the first release stands');
        $this->assertSame(1, \Spatie\Activitylog\Models\Activity::query()->where('log_name', 'fulfillment')
            ->where('subject_id', $this->show->id)->where('description', 'like', 'Show finished%')->count());
    }

    public function test_a_report_filed_with_nobody_signed_in_does_not_release_the_show(): void
    {
        // Background imports and historic backfills run with no user.
        $this->report()->submitReport();

        $this->assertNotReleased($this->show);
    }

    // ── What can be ended ────────────────────────────────────────────────────

    public function test_an_upcoming_show_cannot_be_ended_early(): void
    {
        $later = $this->makeShow('Late Night Breaks', '20:00:00', '23:00:00');
        $tomorrow = $this->makeShow('Tomorrow Breaks', '12:00:00', '15:00:00', BusinessTime::local()->addDay()->toDateString());
        $completion = app(ShowFulfillmentCompletion::class);
        $owner = $this->user('', 'owner@vortex.test');

        foreach ([$later, $tomorrow] as $show) {
            $this->assertFalse($completion->canComplete($show, $this->streamerUser));
            $this->assertFalse($completion->canComplete($show, $owner), 'not even the owner');

            Livewire::actingAs($this->streamerUser)->test(StreamerHome::class)
                ->call('endShow', $show->id)
                ->assertForbidden();

            // Filing a report early files the report, and leaves the show alone.
            $this->actingAs($this->streamerUser);
            $entry = $this->report($show);
            $entry->submitReport();
            $this->assertNotNull($entry->fresh()->submitted_at);
            $this->assertNotReleased($show);
        }

        $this->assertFalse(app(ShowFulfillmentCompletion::class)->finishableFor($this->streamerUser)->contains('id', $later->id));
    }

    public function test_a_show_today_with_no_start_time_can_be_finished_today(): void
    {
        $tbd = $this->makeShow('Time TBD Breaks', null, null);
        $this->assertSame('upcoming', $tbd->scheduleStateAt(BusinessTime::local()), 'the calendar still calls it upcoming');

        $this->actingAs($this->streamerUser);
        $this->report($tbd)->submitReport();

        $this->assertReleasedOnce($tbd);
    }

    public function test_ending_a_show_leaves_its_whatnot_schedule_alone(): void
    {
        $before = $this->show->only(['show_date', 'start_time', 'end_time', 'status', 'title']);
        $before = array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v, $before);

        app(ShowFulfillmentCompletion::class)->complete($this->show->id, $this->streamerUser);

        $after = array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v,
            $this->show->fresh()->only(['show_date', 'start_time', 'end_time', 'status', 'title']));
        $this->assertSame($before, $after);
    }

    // ── Who may end a show ───────────────────────────────────────────────────

    public function test_owner_admin_supervisor_and_the_assigned_streamer_may_end_a_show(): void
    {
        $completion = app(ShowFulfillmentCompletion::class);
        $allowed = [
            'owner' => $this->user('', 'owner@vortex.test'),
            'admin' => $this->user('admin'),
            'show supervisor' => $this->supervisor(),
            'assigned streamer' => $this->streamerUser,
        ];

        foreach ($allowed as $who => $user) {
            $this->assertTrue($completion->canComplete($this->show, $user), "$who may end the show");
        }

        $this->assertFalse($completion->canComplete($this->show, $this->otherStreamerUser), 'an unassigned streamer may not');
        $this->assertFalse($completion->canComplete($this->show, $this->worker), 'a packer may not');
        $this->assertFalse($completion->canComplete($this->show, null));
    }

    public function test_the_show_supervisor_ends_a_show_from_the_shows_calendar(): void
    {
        Livewire::actingAs($this->supervisor())->test(Shows::class)
            ->call('endShowForFulfillment', $this->show->id)
            ->assertOk();

        $this->assertReleasedOnce($this->show);
    }

    public function test_an_unassigned_streamer_is_refused_on_the_server(): void
    {
        Livewire::actingAs($this->otherStreamerUser)->test(Shows::class)
            ->call('endShowForFulfillment', $this->show->id)
            ->assertForbidden();

        Livewire::actingAs($this->otherStreamerUser)->test(StreamerHome::class)
            ->call('endShow', $this->show->id)
            ->assertForbidden();

        try {
            app(ShowFulfillmentCompletion::class)->complete($this->show->id, $this->otherStreamerUser);
            $this->fail('The service let an unassigned streamer end the show.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertFalse(app(ShowFulfillmentCompletion::class)->finishableFor($this->otherStreamerUser)->contains('id', $this->show->id));
        $this->assertNotReleased($this->show);
    }

    // ── Where the streamer finds it ──────────────────────────────────────────

    public function test_my_dashboard_lists_the_show_under_finish_a_show(): void
    {
        Livewire::actingAs($this->streamerUser)->test(StreamerHome::class)
            ->assertSee('Finish a show')
            ->assertSee('Vortex Breaks — Evening Show')
            ->assertSee('End Show');

        Livewire::actingAs($this->otherStreamerUser)->test(StreamerHome::class)
            ->assertDontSee('Finish a show');
    }

    public function test_the_streamer_hub_end_show_button_releases_the_show(): void
    {
        Livewire::actingAs($this->streamerUser)->test(StreamerHub::class)
            ->assertSee('Finish a show')
            ->callAction('endShow', arguments: ['id' => $this->show->id]);

        $this->assertReleasedOnce($this->show);

        Livewire::actingAs($this->streamerUser)->test(StreamerHub::class)
            ->assertDontSee('Finish a show');
    }

    // ── How fulfillment hears about it ───────────────────────────────────────

    public function test_fulfillment_is_told_only_after_the_save_commits(): void
    {
        DB::transaction(function () {
            app(ShowFulfillmentCompletion::class)->complete($this->show->id, $this->streamerUser);
            Notification::assertNothingSent();
        });

        $this->assertReleasedOnce($this->show);
    }

    public function test_nobody_is_told_when_the_save_rolls_back(): void
    {
        try {
            DB::transaction(function () {
                app(ShowFulfillmentCompletion::class)->complete($this->show->id, $this->streamerUser);
                throw new \RuntimeException('report failed to save');
            });
        } catch (\RuntimeException) {
        }

        $this->assertNotReleased($this->show);
        Notification::assertNothingSent();
    }

    public function test_the_alert_follows_each_persons_notification_preferences(): void
    {
        $muted = $this->user('fulfillment');
        $muted->streamer()->firstOrFail()->update(['status' => 'active']);
        $muted->forceFill(['notifications_enabled' => false])->save();
        $assigned = $this->user('fulfillment');
        $assigned->streamer()->firstOrFail()->update(['status' => 'active']);
        $this->show->fulfillmentUsers()->sync([$assigned->id]);

        app(ShowFulfillmentCompletion::class)->complete($this->show->id, $this->streamerUser);

        $this->assertNotNull($this->show->fresh()->fulfillment_ended_at);
        $this->assertSame(FulfillmentRun::READY, $this->show->fulfillmentRuns()->sole()->status);
        Notification::assertNotSentTo($this->worker, VortexAlert::class); // another worker's assigned show is private
        Notification::assertSentToTimes($assigned, VortexAlert::class, 1);
        Notification::assertNotSentTo($muted, VortexAlert::class);
        Notification::assertNotSentTo($this->streamerUser, VortexAlert::class);
    }
}
