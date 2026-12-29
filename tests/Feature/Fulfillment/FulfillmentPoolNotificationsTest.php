<?php

namespace Tests\Feature\Fulfillment;

use App\Filament\Pages\MyNotifications;
use App\Models\Setting;
use App\Models\Show;
use App\Models\User;
use App\Notifications\VortexAlert;
use App\Services\FulfillmentQueue;
use App\Services\FulfillmentRunService;
use App\Services\NotificationRouter;
use App\Support\AdminModules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FulfillmentPoolNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['fulfillment', 'fulfillment_admin', 'streamer'] as $role) Role::findOrCreate($role, 'web');
        Setting::set('enabled_admin_modules', json_encode(['streams', 'fulfillment', 'inventory']));
        AdminModules::flushMemo();
        config(['mail.notification_emails_enabled' => true, 'mail.default' => 'array']);
        Setting::set('notify_email_enabled', '1');
        Notification::fake();
    }

    protected function tearDown(): void
    {
        AdminModules::flushMemo();
        parent::tearDown();
    }

    private function worker(bool $inApp = true, bool $email = true): User
    {
        $prefs = ['in_app' => $inApp, 'email' => $email];
        $user = User::factory()->create(['notification_preferences' => [
            'fulfillment_show_ready' => $prefs,
            'fulfillment_returned_to_pool' => $prefs,
        ]]);
        $user->assignRole('fulfillment');
        $user->streamer()->firstOrFail()->update(['status' => 'active']);
        return $user;
    }

    private function readyShow(?User $assigned = null): Show
    {
        $show = Show::create(['title' => 'Ready test show', 'show_date' => today()->toDateString(),
            'status' => 'draft', 'is_operational' => true]);
        if ($assigned) $show->fulfillmentUsers()->attach($assigned->id);
        $show->forceFill(['fulfillment_ended_at' => now()])->save();
        return $show;
    }

    private function assertDelivery(User $user, string $event, array $expected, string $link): void
    {
        Notification::assertSentTo($user, VortexAlert::class, function (VortexAlert $alert, array $channels) use ($event, $expected, $link) {
            return $alert->notificationEvent() === $event
                && $channels === $expected
                && str_contains((string) (array_values($alert->links)[0] ?? ''), 'packing='.$link);
        });
    }

    public function test_new_pool_ready_and_return_notifications_respect_individual_channels_and_are_not_duplicated(): void
    {
        $both = $this->worker();
        $inApp = $this->worker(true, false);
        $mail = $this->worker(false, true);
        $off = $this->worker(false, false);
        $inactive = $this->worker();
        $inactive->streamer()->firstOrFail()->update(['status' => 'inactive']);
        $outsider = User::factory()->create();
        $outsider->assignRole('streamer');

        $show = $this->readyShow();
        $queue = app(FulfillmentQueue::class);
        $queue->sync();
        $queue->sync();
        $run = $show->fulfillmentRuns()->sole();
        $queue->announceReady($run, $show);

        foreach ([[$both, ['database','mail']], [$inApp, ['database']], [$mail, ['mail']]] as [$worker, $channels]) {
            $this->assertDelivery($worker, 'fulfillment_show_ready', $channels, 'ready');
            Notification::assertSentToTimes($worker, VortexAlert::class, 1);
        }
        foreach ([$off, $inactive, $outsider] as $worker) Notification::assertNotSentTo($worker, VortexAlert::class);

        $service = app(FulfillmentRunService::class);
        $service->claimReadyRun($run->id, $both);
        $service->returnToPool($run->id, $both);
        $manager = User::factory()->create();
        $manager->assignRole('fulfillment_admin');
        $service->returnToPool($run->id, $manager); // already unassigned
        $queue->announceReady($run->fresh(), $show);
        foreach ([[$both, ['database','mail']], [$inApp, ['database']], [$mail, ['mail']]] as [$worker, $channels]) {
            $this->assertDelivery($worker, 'fulfillment_returned_to_pool', $channels, 'ready');
            Notification::assertSentToTimes($worker, VortexAlert::class, 2);
        }
        foreach ([$off, $inactive, $outsider] as $worker) Notification::assertNotSentTo($worker, VortexAlert::class);
    }

    public function test_assigned_ready_notification_does_not_reveal_other_workers_shows(): void
    {
        $assigned = $this->worker();
        $other = $this->worker();
        $show = $this->readyShow($assigned);
        app(FulfillmentQueue::class)->sync();
        $this->assertDelivery($assigned, 'fulfillment_show_ready', ['database','mail'], 'mine');
        Notification::assertNotSentTo($other, VortexAlert::class);
    }

    public function test_existing_admin_in_app_only_rule_is_upgraded_without_enrolling_unset_workers(): void
    {
        $unset = User::factory()->create();
        $unset->assignRole('fulfillment');
        $optedOut = $this->worker(true, false);
        $optedIn = $this->worker(false, true);
        $router = app(NotificationRouter::class);
        $rule = $router->rule('fulfillment_show_ready');
        $rules = ['fulfillment_show_ready' => [...$rule, 'email' => false],
            'fulfillment_returned_to_pool' => $router->rule('fulfillment_returned_to_pool')];
        $router->saveRules($rules);
        $migration = require database_path('migrations/2026_12_29_150000_enable_fulfillment_ready_email.php');
        $migration->up();
        $migration->up();
        $saved = json_decode((string) Setting::get('notification_rules'), true);
        $this->assertSame($rules['fulfillment_returned_to_pool'], $saved['fulfillment_returned_to_pool']);
        $this->assertSame([...$rules['fulfillment_show_ready'], 'email' => true], $saved['fulfillment_show_ready']);
        $this->assertFalse($unset->fresh()->notificationPreference('fulfillment_show_ready')['email']);
        $this->assertFalse($optedOut->fresh()->notificationPreference('fulfillment_show_ready')['email']);
        $this->assertTrue($optedIn->fresh()->notificationPreference('fulfillment_show_ready')['email']);

        Livewire::actingAs($unset)->test(MyNotifications::class)
            ->assertSeeHtml('wire:model="prefs.fulfillment_show_ready.email"')
            ->assertSeeHtml('wire:model="prefs.fulfillment_returned_to_pool.email"')
            ->set('prefs.fulfillment_show_ready.email', true)->call('save')->assertHasNoErrors();
        $this->assertTrue($unset->fresh()->notificationPreference('fulfillment_show_ready')['email']);
    }
}
