<?php

namespace Tests\Feature\Communications;

use App\Filament\Pages\Communications;
use App\Filament\Resources\RoleResource;
use App\Livewire\AnnouncementPreview;
use App\Models\TeamAnnouncement;
use App\Models\TeamConversation;
use App\Models\TeamMessage;
use App\Models\User;
use App\Services\TeamCommunications;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CommunicationsPreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $person;
    private TeamCommunications $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['chatify-preview.available' => true]);
        $this->withoutVite();
        $this->enableAdminModules();
        config(['app.owner_email' => 'owner@example.test', 'app.display_timezone' => 'America/Chicago']);
        Carbon::setTestNow(Carbon::parse('2026-10-20 16:00:00', 'UTC'));
        $this->owner = User::factory()->create(['email' => 'owner@example.test']);
        $this->person = User::factory()->create(['name' => 'Preview Recipient']);
        $this->service = app(TeamCommunications::class);
        $this->actingAs($this->owner);
        Notification::fake(); Mail::fake(); Queue::fake();
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function draft(array $overrides = []): TeamAnnouncement
    {
        return $this->service->saveAnnouncement($this->owner, $overrides + [
            'title' => 'Team update', 'body' => 'A private preview notice', 'tone' => 'info', 'audience' => 'all', 'role_ids' => [], 'user_ids' => [],
            'show_banner' => true, 'email_requested' => true, 'push_requested' => true, 'starts_at' => '2026-10-20T10:00', 'ends_at' => '2026-10-20T12:00',
        ]);
    }

    public function test_owner_and_admins_can_open_pilot_but_fulfillment_admins_and_staff_cannot(): void
    {
        Livewire::test(Communications::class)->assertSee('Admin pilot')->assertSee('Messages')->assertSee('Announcements');
        $this->assertArrayNotHasKey(Communications::class, RoleResource::pageOptions());
        foreach (['admin', 'super_admin'] as $role) {
            $user = User::factory()->create();
            $user->assignRole(Role::findOrCreate($role, 'web'));
            $this->actingAs($user);
            $this->assertTrue(Communications::canAccess());
            Livewire::test(Communications::class)->assertSee('Admin pilot');
            Livewire::test(AnnouncementPreview::class)->assertStatus(200);
        }
        foreach (['fulfillment_admin', 'streamer', null] as $role) {
            $user = User::factory()->create();
            if ($role) $user->assignRole(Role::findOrCreate($role, 'web'));
            $this->actingAs($user);
            $this->assertFalse(Communications::canAccess());
            Livewire::test(Communications::class)->assertForbidden();
            Livewire::test(AnnouncementPreview::class)->assertStatus(200);
            $this->get(Communications::getUrl(panel: 'admin'))->assertForbidden();
        }
    }

    public function test_admin_navigation_links_directly_to_announcements(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
        $url = Communications::getUrl(['tab' => 'announcements'], panel: 'admin');

        $this->get($url)->assertOk()->assertSee('Team announcements')
            ->assertSee('href="'.e($url).'"', false)
            ->assertDontSee('aria-label="Communication workspace"', false);
    }

    public function test_wizard_saves_and_publishes_an_announcement_in_one_action(): void
    {
        Livewire::test(Communications::class)
            ->call('changeTab', 'announcements')
            ->call('newAnnouncement')
            ->set('announcement.title', 'Publish directly')
            ->set('announcement.body', 'A note for one person')
            ->set('announcement.audience', 'users')
            ->set('announcement.user_ids', [(string) $this->person->id])
            ->call('saveAndPublishAnnouncement')
            ->assertHasNoErrors()
            ->assertDispatched('close-modal', id: 'communication-announcement');

        $announcement = TeamAnnouncement::firstWhere('title', 'Publish directly');
        $this->assertFalse($announcement->is_preview);
        $this->assertSame('published', $announcement->status);
        $this->assertSame([$this->person->id], $announcement->user_ids);
    }

    public function test_live_targeted_banner_is_visible_only_to_its_intended_recipient(): void
    {
        $announcement = $this->draft([
            'title' => 'Live update for one person',
            'audience' => 'users',
            'user_ids' => [(string) $this->person->id],
        ]);
        $this->service->publishAnnouncement($this->owner, $announcement->id);
        // Older checkbox submissions stored IDs as strings.
        $announcement->update(['user_ids' => [(string) $this->person->id]]);
        $this->draft(['title' => 'Private admin preview'])
            ->update(['status' => 'published', 'published_at' => now()]);

        $url = route('communications.announcements.acknowledge', $announcement);
        $this->actingAs(User::factory()->create());
        Livewire::test(AnnouncementPreview::class)->assertStatus(200);
        $this->postJson($url)->assertForbidden();

        $this->actingAs($this->person);
        Livewire::test(AnnouncementPreview::class)
            ->assertSee('Live update for one person')
            ->assertDontSee('Private admin preview')
            ->call('acknowledge', $announcement->id, $announcement->fresh()->acknowledgmentToken())
            ->assertSee('Acknowledged')
            ->call('dismiss', $announcement->id)
            ->assertDontSee('Live update for one person');
    }

    public function test_admin_can_delete_archived_and_published_announcements(): void
    {
        $archived = $this->draft(['title' => 'Archived update']);
        $this->service->archive($this->owner, $archived->id);
        $published = $this->draft(['title' => 'Published update']);
        $this->service->publishAnnouncement($this->owner, $published->id);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);

        Livewire::test(Communications::class)->call('changeTab', 'announcements')
            ->assertSee('Archived update')->assertSee('Published update')
            ->call('deleteAnnouncement', $archived->id)->assertDontSee('Archived update')
            ->call('deleteAnnouncement', $published->id)->assertDontSee('Published update');

        $this->assertModelMissing($archived);
        $this->assertModelMissing($published);
    }

    public function test_publish_schedules_selected_channels_for_the_audience_once(): void
    {
        config(['mail.notification_emails_enabled' => true]);
        \App\Models\Setting::set('notify_email_enabled', true);
        $announcement = $this->draft([
            'audience' => 'users', 'user_ids' => [$this->person->id],
            'starts_at' => '2026-10-20T11:30',
        ]);

        $this->service->publishPreview($this->owner, $announcement->id);
        Notification::assertNothingSent();

        Notification::swap(new \Illuminate\Notifications\ChannelManager(app()));
        $this->service->publishAnnouncement($this->owner, $announcement->id);
        $this->service->publishAnnouncement($this->owner, $announcement->id);

        $jobs = Queue::pushed(\App\Jobs\DeliverTrackedAnnouncement::class);
        $this->assertCount(3, $jobs);
        $rows = \Illuminate\Support\Facades\DB::table('team_announcement_deliveries')
            ->where('announcement_id', $announcement->id)->get();
        $this->assertCount(3, $rows);
        $this->assertEqualsCanonicalizing(['mail', 'database', 'push'], $rows->pluck('channel')->all());
        foreach ($jobs as $job) {
            $row = $rows->firstWhere('id', $job->deliveryId);
            $this->assertNotNull($row);
            $this->assertEquals($this->person->id, $row->user_id);
            $this->assertSame('pending', $row->status);
            $this->assertTrue($job->delay->equalTo($announcement->starts_at));
            $this->assertTrue($job->afterCommit);
        }

        $notification = new \App\Notifications\TeamAnnouncementAlert($announcement->fresh());
        $this->assertFalse($notification->shouldSend($this->person, 'mail'));
        Carbon::setTestNow($announcement->starts_at);
        $this->assertTrue($notification->shouldSend($this->person, 'mail'));
        $this->service->archive($this->owner, $announcement->id);
        $notification->announcement->refresh();
        $this->assertFalse($notification->shouldSend($this->person, 'mail'));
    }

    public function test_push_without_registered_devices_is_skipped_and_not_retried(): void
    {
        $announcement = $this->draft([
            'audience' => 'users', 'user_ids' => [$this->person->id],
            'starts_at' => '2026-10-20T10:00',
        ]);
        $this->service->publishAnnouncement($this->owner, $announcement->id);
        $delivery = \Illuminate\Support\Facades\DB::table('team_announcement_deliveries')
            ->where('announcement_id', $announcement->id)->where('user_id', $this->person->id)
            ->where('channel', 'push')->first();
        $this->assertNotNull($delivery);
        $job = new \App\Jobs\DeliverTrackedAnnouncement((int) $delivery->id);
        $job->handle();
        $this->assertDatabaseHas('team_announcement_deliveries', ['id' => $delivery->id, 'status' => 'skipped', 'sent_at' => null]);
        $job->handle();
        $this->assertDatabaseHas('team_announcement_deliveries', ['id' => $delivery->id, 'status' => 'skipped', 'sent_at' => null]);
    }

    public function test_preview_gates_recheck_access_on_livewire_updates(): void
    {
        $page = Livewire::test(Communications::class);
        $this->actingAs($this->person);
        $page->call('changeTab', 'announcements')->assertForbidden();
    }

    public function test_direct_chats_are_reused_and_group_members_are_stored_without_notifications(): void
    {
        $chat = $this->service->start($this->owner, ['kind' => 'direct', 'title' => null, 'members' => [$this->person->id]]);
        $again = $this->service->start($this->owner, ['kind' => 'direct', 'members' => [$this->person->id]]);
        $this->assertSame($chat->id, $again->id);
        $group = $this->service->start($this->owner, ['kind' => 'group', 'title' => 'Stream team', 'members' => [$this->person->id]]);
        $this->assertSame('Stream team', $group->title);
        $this->assertCount(2, $group->members);
        $this->assertTrue($chat->is_preview);
        $this->assertTrue($group->is_preview);
        Notification::assertNothingSent(); Mail::assertNothingOutgoing(); Queue::assertNothingPushed();
    }

    public function test_privileged_pilot_prevents_adding_non_admin_recipients(): void
    {
        config(['chatify-preview.privileged_preview_enabled' => true, 'chatify-preview.team_enabled' => false]);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $chat = $this->service->start($this->owner, ['kind' => 'direct', 'members' => [$admin->id]]);
        $this->actingAs($admin);
        $this->service->send($admin, $chat->id, 'Pilot chat works', (string) Str::uuid());
        $this->assertDatabaseHas('team_messages', ['conversation_id' => $chat->id, 'body' => 'Pilot chat works']);

        $this->expectException(ValidationException::class);
        $this->service->start($this->owner, ['kind' => 'direct', 'members' => [$this->person->id]]);
    }

    public function test_messages_are_member_scoped_idempotent_escaped_and_private(): void
    {
        $chat = $this->service->start($this->owner, ['kind' => 'direct', 'members' => [$this->person->id]]);
        $key = (string) Str::uuid();
        $body = '<script>alert("unsafe")</script>';
        $a = $this->service->send($this->owner, $chat->id, $body, $key);
        $b = $this->service->send($this->owner, $chat->id, $body, $key);
        $this->assertSame($a->id, $b->id);
        $this->assertDatabaseCount('team_messages', 1);
        $this->assertDatabaseHas('team_conversation_members', ['conversation_id' => $chat->id, 'user_id' => $this->owner->id, 'last_read_message_id' => $a->id]);
        Livewire::test(Communications::class)->call('selectConversation', $chat->id)->assertSee($body)->assertDontSeeHtml($body);
        $this->actingAs($this->person);
        Livewire::test(Communications::class)->assertForbidden();
        Notification::assertNothingSent(); Mail::assertNothingOutgoing(); Queue::assertNothingPushed();
    }

    public function test_even_owner_cannot_open_or_post_to_a_conversation_they_do_not_belong_to(): void
    {
        $chat = TeamConversation::create(['kind' => 'group', 'title' => 'Other conversation', 'is_preview' => true, 'created_by' => $this->person->id]);
        $chat->members()->attach($this->person->id);
        Livewire::test(Communications::class)->assertDontSee('Other conversation');
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $this->service->send($this->owner, $chat->id, 'Cannot post here', (string) Str::uuid());
    }

    public function test_new_direct_chat_and_composer_work_in_livewire(): void
    {
        Livewire::test(Communications::class)->set('directMember', (string) $this->person->id)->call('startChat')
            ->set('body', 'Testing the owner-only inbox')->call('sendMessage')->assertSet('body', '')->assertSee('Testing the owner-only inbox');
        $this->assertDatabaseCount('team_messages', 1);
        Notification::assertNothingSent(); Mail::assertNothingOutgoing(); Queue::assertNothingPushed();
    }

    public function test_announcements_resolve_everyone_roles_or_selected_users_without_delivery(): void
    {
        $streamer = Role::findOrCreate('streamer', 'web');
        $this->person->assignRole($streamer);
        $everyone = $this->draft();
        $roles = $this->draft(['audience' => 'roles', 'role_ids' => [$streamer->id]]);
        $users = $this->draft(['audience' => 'users', 'user_ids' => [$this->person->id]]);
        $this->assertSame(2, $this->service->recipientCount($this->owner, $everyone));
        $this->assertSame(1, $this->service->recipientCount($this->owner, $roles));
        $this->assertSame(1, $this->service->recipientCount($this->owner, $users));
        foreach ([$everyone, $roles, $users] as $a) $this->service->publishPreview($this->owner, $a->id);
        Notification::assertNothingSent(); Mail::assertNothingOutgoing(); Queue::assertNothingPushed();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_banner_start_end_draft_archive_and_owner_preview_are_enforced_in_central_time(): void
    {
        $a = $this->draft();
        $this->assertSame('2026-10-20 15:00:00', $a->starts_at->format('Y-m-d H:i:s'));
        $this->assertCount(0, $this->service->banners($this->owner));
        $this->service->publishPreview($this->owner, $a->id);
        Livewire::test(AnnouncementPreview::class)->assertSee('Team update')->assertSee('Admin pilot');
        Carbon::setTestNow(Carbon::parse('2026-10-20 17:00:00', 'UTC'));
        $this->assertCount(0, $this->service->banners($this->owner));
        Carbon::setTestNow(Carbon::parse('2026-10-20 14:59:59', 'UTC'));
        $this->assertCount(0, $this->service->banners($this->owner));
        Carbon::setTestNow(Carbon::parse('2026-10-20 15:00:00', 'UTC'));
        $this->assertCount(1, $this->service->banners($this->owner));
        $this->service->archive($this->owner, $a->id);
        $this->assertCount(0, $this->service->banners($this->owner));
    }

    public function test_announcement_editor_round_trips_dates_and_preserves_published_status(): void
    {
        $a = $this->draft();
        $this->service->publishPreview($this->owner, $a->id);
        Livewire::test(Communications::class)->call('changeTab', 'announcements')->call('editAnnouncement', $a->id)
            ->assertSet('announcement.starts_at', '2026-10-20T10:00')->assertSet('announcement.ends_at', '2026-10-20T12:00')
            ->set('announcement.title', 'Edited update')->call('saveAnnouncement')->assertHasNoErrors()->assertSee('Edited update');
        $this->assertSame('published', $a->fresh()->status);
        $this->assertCount(1, $this->service->banners($this->owner));
    }

    public function test_banner_only_publish_pause_resume_and_content_version(): void
    {
        $data = [
            'title' => 'Safety update', 'body' => 'Original notice', 'tone' => 'info',
            'audience' => 'users', 'user_ids' => [$this->person->id], 'role_ids' => [],
            'show_banner' => true, 'in_app_requested' => false, 'email_requested' => false,
            'push_requested' => false, 'dismissible' => true,
            'starts_at' => '2026-10-20T10:00', 'ends_at' => '2026-10-20T12:00',
        ];
        $a = $this->service->saveAnnouncement($this->owner, $data);
        $this->service->publishAnnouncement($this->owner, $a->id);
        $token = $a->fresh()->acknowledgmentToken();
        $url = route('communications.announcements.acknowledge', $a);
        $this->actingAs($this->person);
        $this->postJson($url, ['version' => $token])->assertOk();
        $this->postJson($url, ['version' => $token])->assertOk();
        $this->assertSame(1, $a->acknowledgments()->count());
        $this->actingAs($this->owner);
        $this->service->pauseAnnouncement($this->owner, $a->id);
        $this->assertCount(0, $this->service->banners($this->person));
        $this->service->saveAnnouncement($this->owner, array_replace($data, ['ends_at' => '2026-10-20T13:00']), $a->id);
        $this->assertSame('paused', $a->fresh()->status);
        $this->assertSame(1, $a->acknowledgments()->count());
        $this->service->resumeAnnouncement($this->owner, $a->id);
        $this->assertCount(1, $this->service->banners($this->person));
        $this->assertSame($token, $a->fresh()->acknowledgmentToken());
        $this->service->saveAnnouncement($this->owner, array_replace($data, ['body' => 'Revised notice']), $a->id);
        $this->assertSame(0, $a->acknowledgments()->count());
        $this->actingAs($this->person);
        $this->postJson($url, ['version' => $token])->assertStatus(409);
        $this->postJson($url, ['version' => $a->fresh()->acknowledgmentToken()])->assertOk();
        $this->assertSame(1, $a->acknowledgments()->count());
    }

    public function test_invalid_schedules_and_empty_targeted_audiences_cannot_be_saved(): void
    {
        foreach ([['ends_at' => '2026-10-20T09:00'], ['audience' => 'roles', 'role_ids' => []], ['audience' => 'users', 'user_ids' => []]] as $data) {
            try { $this->draft($data); $this->fail('Invalid announcement accepted'); }
            catch (ValidationException) { $this->assertDatabaseCount('team_announcements', 0); }
        }
    }

    public function test_message_history_is_paginated_and_blank_messages_are_rejected(): void
    {
        $chat = $this->service->start($this->owner, ['kind' => 'direct', 'members' => [$this->person->id]]);
        for ($i = 0; $i < 42; $i++) $this->service->send($this->owner, $chat->id, sprintf('History-%03d-END', $i), (string) Str::uuid());
        Livewire::test(Communications::class)->call('selectConversation', $chat->id)
            ->assertSee('History-041-END')->assertDontSee('History-000-END')
            ->call('paginateSection', 'messagePage', 2)->assertSee('History-000-END')->assertSee('History-001-END')->assertDontSee('History-002-END')
            ->set('body', '   ')->call('sendMessage')->assertHasErrors('body');
        $this->assertDatabaseCount('team_messages', 42);
    }

    public function test_expired_announcements_cannot_be_activated_and_live_records_are_not_exposed_in_preview(): void
    {
        $this->draft(['title' => 'Live-only announcement'])->update(['is_preview' => false]);
        Livewire::test(Communications::class)->call('changeTab', 'announcements')->assertDontSee('Live-only announcement');
        $a = $this->draft(['ends_at' => '2026-10-20T10:30']);
        $this->expectException(ValidationException::class);
        $this->service->publishPreview($this->owner, $a->id);
    }

    public function test_inbox_search_groups_and_unread_counts_use_membership_and_read_markers(): void
    {
        $direct = $this->service->start($this->owner, ['kind' => 'direct', 'members' => [$this->person->id]]);
        $group = $this->service->start($this->owner, ['kind' => 'group', 'title' => 'Inventory crew', 'members' => [$this->person->id]]);
        foreach (['Needle one', 'Needle two'] as $body) $direct->messages()->create(['sender_id' => $this->person->id, 'body' => $body, 'client_key' => (string) Str::uuid()]);
        $this->assertSame(2, $this->service->inbox($this->owner)->find($direct->id)->unread_count);
        $this->assertSame([$direct->id], $this->service->inbox($this->owner, 'Needle')->pluck('id')->all());
        $this->assertSame([$direct->id], $this->service->inbox($this->owner, '', 'unread')->pluck('id')->all());
        $this->assertSame([$group->id], $this->service->inbox($this->owner, '', 'groups')->pluck('id')->all());
        Livewire::test(Communications::class)->assertSeeHtml('aria-label="2 unread messages"')->call('selectConversation', $direct->id)->assertDontSeeHtml('aria-label="2 unread messages"')
            ->set('messageSearch', 'Needle one')->assertSee('Needle one');
        $this->assertSame(0, $this->service->inbox($this->owner, '', 'unread')->count());
        $this->actingAs($this->person);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->service->inbox($this->person, 'Needle')->get();
    }

    public function test_attachments_can_be_saved_without_text_and_downloads_require_owner_and_membership(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $chat = $this->service->start($this->owner, ['kind' => 'direct', 'members' => [$this->person->id]]);
        $upload = \Illuminate\Http\UploadedFile::fake()->create('payroll-review.pdf', 20, 'application/pdf');
        $key = (string) Str::uuid();
        $message = $this->service->send($this->owner, $chat->id, '', $key, [$upload]);
        $file = $message->attachments()->firstOrFail();
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($file->path);
        $this->assertSame('payroll-review.pdf', $file->name);
        $this->service->send($this->owner, $chat->id, '', $key, [$upload]);
        $this->assertDatabaseCount('team_message_attachments', 1);
        $this->get(route('communications.attachment', $file->id))->assertOk()->assertDownload('payroll-review.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->person);
        $this->get(route('communications.attachment', $file->id))->assertForbidden();
        $this->actingAs($this->owner);
        $chat->members()->detach($this->owner->id);
        $this->get(route('communications.attachment', $file->id))->assertNotFound();
        Notification::assertNothingSent(); Mail::assertNothingOutgoing(); Queue::assertNothingPushed();
    }

    public function test_attachment_validation_rejects_executable_types_oversized_files_and_too_many_files(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $chat = $this->service->start($this->owner, ['kind' => 'direct', 'members' => [$this->person->id]]);
        foreach ([
            [\Illuminate\Http\UploadedFile::fake()->create('attack.html', 1, 'text/html')],
            [\Illuminate\Http\UploadedFile::fake()->create('huge.pdf', 10241, 'application/pdf')],
            array_fill(0, 4, \Illuminate\Http\UploadedFile::fake()->create('notes.txt', 1, 'text/plain')),
        ] as $files) {
            try { $this->service->send($this->owner, $chat->id, 'Files', (string) Str::uuid(), $files); $this->fail('Unsafe upload accepted'); }
            catch (ValidationException) { $this->assertDatabaseCount('team_messages', 0); }
        }
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('local')->allFiles());
    }

    public function test_livewire_can_attach_and_remove_a_file_before_sending(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $chat = $this->service->start($this->owner, ['kind' => 'direct', 'members' => [$this->person->id]]);
        $file = \Illuminate\Http\UploadedFile::fake()->create('notes.txt', 2, 'text/plain');
        Livewire::test(Communications::class)->call('selectConversation', $chat->id)->set('attachments', [$file])->assertHasNoErrors()
            ->call('removeAttachment', 0)->assertSet('attachments', [])->set('attachments', [$file])->call('sendMessage')->assertHasNoErrors()->assertSee('notes.txt')->assertSet('attachments', []);
        $this->assertDatabaseCount('team_message_attachments', 1);
    }

    public function test_announcement_filters_preview_activation_and_dismissal_are_persisted(): void
    {
        $a = $this->draft(['title' => 'Scheduled message', 'starts_at' => '2026-10-20T11:30', 'ends_at' => '2026-10-20T12:30']);
        $this->service->publishPreview($this->owner, $a->id);
        $active = $this->draft(['title' => 'Active message', 'dismissible' => true, 'in_app_requested' => false]);
        $this->service->publishPreview($this->owner, $active->id);
        Livewire::test(Communications::class)->call('changeTab', 'announcements')->set('announcementFilter', 'scheduled')->assertSee('Scheduled message')->assertDontSee('Active message');
        Livewire::test(AnnouncementPreview::class)->assertSee('Active message')->call('dismiss', $active->id)->assertDontSee('Active message');
        $this->service->publishPreview($this->owner, $active->id);
        Livewire::test(AnnouncementPreview::class)->assertSee('Active message');
        Livewire::test(Communications::class)->call('editAnnouncement', $active->id)->assertSet('announcement.dismissible', true)->assertSet('announcement.in_app_requested', false)
            ->set('announcement.title', 'Preview from editor')->call('saveAnnouncement', true)->assertHasNoErrors();
        $this->assertSame('published', $active->fresh()->status);
        Notification::assertNothingSent(); Mail::assertNothingOutgoing(); Queue::assertNothingPushed();
    }

    public function test_non_dismissible_banner_rejects_dismissal(): void
    {
        $a = $this->draft(['dismissible' => false]);
        $this->service->publishPreview($this->owner, $a->id);
        Livewire::test(AnnouncementPreview::class)->call('dismiss', $a->id)->assertForbidden();
    }

    public function test_preview_banner_is_visible_to_admin_but_not_staff(): void
    {
        $a = $this->draft(['title' => 'Pilot preview banner']);
        $this->service->publishPreview($this->owner, $a->id);
        $this->get(\App\Filament\Pages\DashboardImproved::getUrl(panel: 'admin'))->assertOk()->assertSee('Pilot preview banner');

        $this->person->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($this->person);
        $this->get(\App\Filament\Pages\DashboardImproved::getUrl(panel: 'admin'))->assertOk()->assertSee('Pilot preview banner');

        $staff = User::factory()->create();
        $staff->assignRole(Role::findOrCreate('fulfillment_admin', 'web'));
        $this->actingAs($staff);
        $this->assertFalse(TeamCommunications::canAccess($staff));
        $this->assertStringNotContainsString('vx-chatify-shell', view('filament.components.global-communications-widget')->render());
        Livewire::test(AnnouncementPreview::class)->assertStatus(200);
    }
}
