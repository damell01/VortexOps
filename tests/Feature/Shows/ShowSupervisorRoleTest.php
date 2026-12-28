<?php

namespace Tests\Feature\Shows;

use App\Filament\Pages\WhatnotSheetCheck;
use App\Filament\Resources\ShowResource;
use App\Filament\Resources\ShowResource\Pages\EditShow;
use App\Filament\Resources\ShowResource\Pages\ReviewShowChannels;
use App\Filament\Resources\ShowResource\Pages\ReviewShowStreamers;
use App\Filament\Resources\StreamerLogResource;
use App\Filament\Resources\StreamerLogResource\Pages\EditStreamerLogEntry;
use App\Filament\Resources\StreamerLogResource\Pages\ListStreamerLogEntries;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Payout;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WhatnotChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Streamer Supervisor: a streamer who can also see, create and edit every
 * show and work the Shows menu, including report cost and estimated pay,
 * without access to company-wide profitability.
 */
class ShowSupervisorRoleTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;
    private Streamer $own;
    private Streamer $other;
    private Show $otherShow;
    private StreamerLogEntry $otherReport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->enableAdminModules();
        foreach (['admin', 'streamer'] as $role) Role::findOrCreate($role, 'web');

        $channel = WhatnotChannel::create(['name' => 'Vortex Cards', 'whatnot_username' => 'vortexcards', 'status' => 'active']);

        $this->artisan('roles:show-supervisor')->assertSuccessful();
        $this->supervisor = User::factory()->create(['email' => 'brandon@test.com']);
        $this->supervisor->assignRole('streamer');
        $this->own = Streamer::create(['whatnot_channel_id' => $channel->id, 'name' => 'Brandon', 'payout_type' => 'hourly', 'hourly_rate' => 21, 'user_id' => $this->supervisor->id]);
        $this->artisan('roles:show-supervisor', ['email' => 'brandon@test.com'])->assertSuccessful();

        $this->other = Streamer::create(['whatnot_channel_id' => $channel->id, 'name' => 'Tyler', 'payout_type' => 'profit_share', 'payout_percentage' => 20, 'user_id' => User::factory()->create()->id]);
        $this->otherShow = Show::create([
            'whatnot_channel_id' => $channel->id, 'title' => 'TYLER SUNDAY BREAKS', 'show_date' => \App\Support\BusinessTime::local()->subDay()->toDateString(),
            'gross_revenue' => 5000, 'whatnot_net' => 4100, 'status' => 'reconciled',
        ]);
        $this->otherShow->streamers()->attach($this->other->id);
        $this->otherReport = StreamerLogEntry::create(['show_id' => $this->otherShow->id, 'streamer_id' => $this->other->id, 'status' => 'streamer_reviewed', 'product_cost' => 1234.56]);
        Payout::create(['show_id' => $this->otherShow->id, 'streamer_id' => $this->other->id, 'whatnot_channel_id' => $channel->id, 'payout_type' => 'profit_share', 'calculated_payout' => 777.77, 'status' => 'draft', 'weekly_payout_batch_id' => \App\Models\WeeklyPayoutBatch::create(['week_start' => now()->startOfWeek(), 'week_end' => now()->endOfWeek(), 'status' => 'draft'])->id]);

        $this->supervisor = $this->supervisor->fresh();
        $this->actingAs($this->supervisor);
    }

    public function test_the_role_is_added_on_top_of_the_streamer_role(): void
    {
        $this->assertTrue($this->supervisor->hasRole('streamer'));
        $this->assertTrue($this->supervisor->hasRole(User::SHOW_SUPERVISOR_ROLE));
        // Operational admin pages are now intentionally available, but
        // actual admin roles and financial access remain distinct.
        $this->assertTrue($this->supervisor->isShowSupervisor());
        $this->assertTrue($this->supervisor->isAdmin());
        $this->assertFalse($this->supervisor->hasAnyRole(['admin', 'super_admin']));
        $this->assertFalse($this->supervisor->canSeeBusinessFinancials());
        $this->assertTrue($this->supervisor->canManageShows());
        $this->assertFalse($this->supervisor->canSeeShowMoney());
    }

    public function test_the_command_refuses_someone_who_is_not_a_streamer_and_can_remove_it(): void
    {
        User::factory()->create(['email' => 'nope@test.com']);
        $this->artisan('roles:show-supervisor', ['email' => 'nope@test.com'])->assertFailed();
        $this->assertFalse(User::firstWhere('email', 'nope@test.com')->hasRole(User::SHOW_SUPERVISOR_ROLE));

        $this->artisan('roles:show-supervisor', ['email' => 'brandon@test.com', '--remove' => true])->assertSuccessful();
        $fresh = User::firstWhere('email', 'brandon@test.com');
        $this->assertFalse($fresh->hasRole(User::SHOW_SUPERVISOR_ROLE));
        $this->assertTrue($fresh->hasRole('streamer'), 'removing the supervisor role leaves them a streamer');
    }

    public function test_a_supervisor_sees_creates_and_edits_every_show(): void
    {
        $this->assertTrue(ShowResource::canCreate());
        $this->assertTrue(ShowResource::canEdit($this->otherShow));
        $this->assertTrue(ShowResource::getEloquentQuery()->whereKey($this->otherShow->id)->exists());
        $this->assertTrue(ReviewShowChannels::canAccess());
        $this->assertTrue(ReviewShowStreamers::canAccess());
        $this->assertFalse(ShowResource::canDelete($this->otherShow), 'deleting shows stays with admins');
    }

    public function test_supervisor_can_open_show_editor_with_stale_role_settings(): void
    {
        foreach (['role_hidden_nav', 'role_readonly_nav'] as $key) {
            \App\Models\Setting::set($key, json_encode([
                'streamer' => [ShowResource::class],
                User::SHOW_SUPERVISOR_ROLE => [ShowResource::class],
            ]));
        }
        \App\Support\NavVisibility::flushMemo();
        $this->assertTrue($this->supervisor->can('update', $this->otherShow));
        $this->get(ShowResource::getUrl('edit', ['record' => $this->otherShow], panel: 'admin'))
            ->assertOk()->assertDontSee('777.77');
    }

    public function test_editing_another_streamers_show_hides_pay_and_profit(): void
    {
        Livewire::test(EditShow::class, ['record' => $this->otherShow->getRouteKey()])
            ->assertOk()
            ->assertSchemaStateSet(['title' => 'TYLER SUNDAY BREAKS'])
            ->fillForm(['title' => 'Edited show title'])->call('save')->assertHasNoFormErrors()
            ->assertDontSee('777.77')
            ->assertDontSee('Profit & Loss');
        $this->assertSame('Edited show title', $this->otherShow->fresh()->title);
    }

    public function test_the_report_inbox_lists_every_report_with_cost_and_estimated_pay(): void
    {
        $this->assertTrue(StreamerLogResource::getEloquentQuery()->whereKey($this->otherReport->id)->exists());
        $this->assertTrue(StreamerLogResource::shouldRegisterNavigation());

        Livewire::test(ListStreamerLogEntries::class)
            ->assertOk()
            ->loadTable()
            ->assertCanSeeTableRecords([$this->otherReport])
            ->assertSee('1,234.56')
            ->assertSee('777.77');
    }

    public function test_another_streamers_report_is_editable_with_cost_and_estimated_pay(): void
    {
        $this->assertTrue(StreamerLogResource::supervisorViewingOthers($this->otherReport));
        $this->assertFalse(StreamerLogResource::isLockedForCurrentUser($this->otherReport));

        Livewire::test(EditStreamerLogEntry::class, ['record' => $this->otherReport->getRouteKey()])
            ->assertOk()
            ->assertSee('1,234.56')
            ->assertSee('Estimated Pay')
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_a_supervisor_opens_a_show_report_but_not_business_finance_pages(): void
    {
        $this->get(StreamerLogResource::getUrl('edit', ['record' => $this->otherReport], panel: 'admin'))
            ->assertOk()
            ->assertSee('Estimated Pay');

        foreach ([
            \App\Filament\Pages\ProfitLoss::class,
            \App\Filament\Pages\ReportsOverview::class,
            \App\Filament\Pages\PayrollOverview::class,
            \App\Filament\Pages\AccountingReports::class,
        ] as $page) {
            $this->get($page::getUrl(panel: 'admin'))->assertForbidden();
        }
    }

    public function test_inherited_admin_grants_never_override_supervisor_financial_privacy(): void
    {
        $pages = [
            \App\Filament\Pages\ProfitLoss::class,
            \App\Filament\Pages\ReportsOverview::class,
            \App\Filament\Pages\PayrollOverview::class,
            \App\Filament\Pages\AccountingReports::class,
            \App\Filament\Pages\PayrollSimulator::class,
            \App\Filament\Resources\WeeklyPayoutBatchResource::class,
            \App\Filament\Resources\StreamerLoanResource::class,
        ];
        \App\Support\NavVisibility::setVisibleForRole('admin', array_merge($pages, [\App\Filament\Resources\PayoutResource::class]));
        foreach ($pages as $page) {
            $this->assertTrue(\App\Support\NavVisibility::isHiddenForUser($page, $this->supervisor), $page);
            $this->assertFalse(\App\Support\RoleAccess::grants($page, $this->supervisor), $page);
            $this->assertFalse($page::canAccess(), $page);
        }
        $this->assertFalse(\App\Filament\Resources\PayoutResource::getEloquentQuery()->where('streamer_id', $this->other->id)->exists());
        $this->assertFalse(\App\Filament\Resources\PayoutResource::canDeleteAny());

        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin);
        $this->assertTrue(\App\Filament\Pages\ReportsOverview::canAccess());
        $this->assertTrue(\App\Filament\Resources\PayoutResource::getEloquentQuery()->where('streamer_id', $this->other->id)->exists());
    }

    public function test_whatnot_sheet_check_opens_but_deleting_shows_does_not(): void
    {
        $this->assertTrue(WhatnotSheetCheck::canAccess());
        $this->assertFalse((new WhatnotSheetCheck())->canDeleteShows());
    }

    public function test_only_the_owner_can_grant_the_role(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $target = User::factory()->create();
        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->fillForm(['roles' => [Role::findByName(User::SHOW_SUPERVISOR_ROLE, 'web')->id]])
            ->call('save');

        $this->assertFalse($target->fresh()->hasRole(User::SHOW_SUPERVISOR_ROLE));
    }

    public function test_the_owner_assigns_it_on_the_users_screen_next_to_streamer(): void
    {
        config(['app.owner_email' => 'owner@test.com']);
        $owner = User::factory()->create(['email' => 'owner@test.com']);
        $target = User::factory()->create();
        $target->assignRole('streamer');
        $this->actingAs($owner);

        $this->assertDatabaseHas('roles', ['name' => User::SHOW_SUPERVISOR_ROLE], null);
        $this->assertSame([], \App\Support\NavVisibility::visibleForRole(User::SHOW_SUPERVISOR_ROLE), 'it grants no pages of its own');

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->assertSee('Streamer Supervisor')
            ->fillForm(['roles' => [Role::findByName('streamer', 'web')->id, Role::findByName(User::SHOW_SUPERVISOR_ROLE, 'web')->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $target = $target->fresh();
        $this->assertTrue($target->hasRole('streamer'));
        $this->assertTrue($target->isShowSupervisor());
    }

    public function test_a_supervisor_runs_stock_at_the_warehouse_but_not_other_streamers_shelves(): void
    {
        $main = \App\Models\InventoryLocation::create(['name' => 'Main Storage', 'status' => 'active']);
        $shelf = \App\Models\InventoryLocation::create(['name' => 'Tyler shelf', 'status' => 'active', 'streamer_id' => $this->other->id]);
        $item = \App\Models\InventoryItem::create(['name' => 'Prizm Hobby', 'sku' => 'PRZ-1', 'is_active' => true]);

        $this->assertFalse(\App\Support\InventoryVisibility::isReadOnlyStreamer($this->supervisor));
        $this->assertTrue(\App\Support\StockGate::canChangeAny($this->supervisor));
        $this->assertTrue(\App\Support\StockGate::canChange($this->supervisor, $main));
        $this->assertFalse(\App\Support\StockGate::canChange($this->supervisor, $shelf), "another streamer's shelf is theirs");
        $this->assertEquals([$main->id], \App\Support\StockGate::changeableIds($this->supervisor));
        $this->assertNotContains($shelf->id, \App\Support\InventoryVisibility::locationIdsFor($this->supervisor));

        // A plain streamer is still read-only.
        $plain = $this->other->user;
        $this->assertTrue(\App\Support\InventoryVisibility::isReadOnlyStreamer($plain->assignRole('streamer')));
        $this->assertFalse(\App\Support\StockGate::canChange($plain, $main));
    }

    public function test_a_supervisor_manages_products_including_average_cost(): void
    {
        $item = \App\Models\InventoryItem::create(['name' => 'Prizm Hobby', 'sku' => 'PRZ-1', 'average_cost' => 10, 'sale_price' => 20, 'is_active' => true]);

        $this->assertTrue(\App\Filament\Resources\InventoryItemResource::canCreate());
        $this->assertTrue(\App\Filament\Resources\InventoryItemResource::canEdit($item));
        $this->assertTrue(\App\Services\InventoryAverageCostAdjustment::canAdjust($item));
        $this->assertTrue(\App\Filament\Resources\InventoryItemResource::canDelete($item));

        Livewire::test(\App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem::class, ['record' => $item->getRouteKey()])
            ->assertOk()
            ->assertSee('Margin Potential')
            ->assertActionVisible('stock')
            ->fillForm(['name' => 'Prizm Hobby Box', 'sku' => 'PRZ-2', 'sale_price' => 35])
            ->call('save')
            ->assertHasNoFormErrors();

        $item->refresh();
        $this->assertSame('Prizm Hobby Box', $item->name);
        $this->assertSame('PRZ-2', $item->sku);
        $this->assertEquals(35, (float) $item->sale_price);

        Livewire::test(\App\Filament\Resources\InventoryItemResource\Pages\CreateInventoryItem::class)
            ->assertOk()
            ->fillForm(['name' => 'Select Blaster', 'sku' => 'SEL-1', 'sale_price' => 30])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('products', ['name' => 'Select Blaster', 'sku' => 'SEL-1']);

        app(\App\Services\InventoryItemDeleter::class)->delete($item->fresh());
        $this->assertSoftDeleted('products', ['id' => $item->id]);
    }

    public function test_a_supervisor_can_send_a_submitted_report_back_or_approve_it(): void
    {
        $this->otherReport->update(['submitted_at' => now(), 'approval_status' => 'pending_approval']);

        Livewire::test(EditStreamerLogEntry::class, ['record' => $this->otherReport->getRouteKey()])
            ->assertActionVisible('supervisor_send_back')
            ->assertActionVisible('approve_report')
            ->callAction('supervisor_send_back', ['approval_notes' => 'Two items are missing'])
            ->assertHasNoActionErrors();

        $report = $this->otherReport->fresh();
        $this->assertSame('changes_requested', $report->status);
        $this->assertNull($report->submitted_at);
    }

    public function test_a_supervisor_reads_streamer_hours_but_not_other_staff_and_cannot_edit(): void
    {
        $tylerUser = $this->other->user;
        $tylerUser->update(['name' => 'Tyler Streamer']);
        $tylerUser->assignRole('streamer');
        $packer = User::factory()->create(['name' => 'Pat Packer']);
        $mine = \App\Models\TimeEntry::create(['user_id' => $tylerUser->id, 'clocked_in_at' => now()->subMinutes(50), 'clocked_out_at' => now()->subMinutes(5), 'status' => 'pending']);
        \App\Models\TimeEntry::create(['user_id' => $packer->id, 'clocked_in_at' => now()->subMinutes(50), 'clocked_out_at' => now()->subMinutes(5), 'status' => 'pending']);

        $page = Livewire::test(\App\Filament\Pages\Timekeeping::class)
            ->call('setTab', 'team')->assertSet('tab', 'team')
            ->call('setTab', 'history')
            ->assertSee('Tyler Streamer')
            ->assertDontSee('Pat Packer');

        $this->assertFalse($page->instance()->canEdit($mine));
        $page->assertDontSee('Team hours this week')
            ->assertDontSee('Every entry, editable');
        $service = app(\App\Services\TimeTrackingService::class);
        $this->assertFalse($service->isReviewer($this->supervisor));
        $this->assertFalse(\App\Filament\Pages\TimeAttendance::canAccess());

        // Even a forged action or inherited explicit admin grant cannot
        // turn read-only supervisor access into payroll review.
        \App\Support\NavVisibility::setVisibleForRole('admin', [\App\Filament\Pages\TimeAttendance::class]);
        $this->assertFalse(\App\Support\RoleAccess::grants(\App\Filament\Pages\TimeAttendance::class, $this->supervisor));
        $this->get(\App\Filament\Pages\TimeAttendance::getUrl(panel: 'admin'))->assertForbidden();

        $original = $mine->fresh()->clocked_in_at;
        try {
            $service->edit($mine, $this->supervisor, now()->subHours(3), now()->subHour(), 'Not authorized');
            $this->fail('A supervisor edited another user’s time.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertEquals($original, $mine->fresh()->clocked_in_at);

        $admin = User::factory()->create()->assignRole('admin');
        $this->assertTrue($service->isReviewer($admin));
        $this->actingAs($admin);
        $this->assertTrue(\App\Filament\Pages\TimeAttendance::canAccess());
    }

    public function test_a_supervisor_announces_to_streamers_only_and_manages_only_their_own(): void
    {
        config(['chatify-preview.available' => true]);
        $service = app(\App\Services\TeamCommunications::class);
        $this->assertTrue(\App\Services\TeamCommunications::canAccess($this->supervisor));

        $record = $service->saveAnnouncement($this->supervisor, [
            'title' => 'Sunday lineup', 'body' => 'Check your slots.', 'tone' => 'info', 'audience' => 'all',
            'role_ids' => [], 'user_ids' => [], 'show_banner' => true, 'email_requested' => false, 'push_requested' => false,
            'starts_at' => now()->format('Y-m-d\\TH:i'), 'ends_at' => now()->addDay()->format('Y-m-d\\TH:i'),
        ]);
        $this->assertSame('roles', $record->audience, '"everyone" becomes the streamers');
        $this->assertSame([Role::findByName('streamer', 'web')->id], array_map('intval', $record->role_ids));

        $adminsOwn = \App\Models\TeamAnnouncement::create(['created_by' => User::factory()->create()->id, 'is_preview' => true, 'status' => 'draft', 'title' => 'Payroll', 'body' => 'x', 'tone' => 'info', 'audience' => 'all', 'role_ids' => [], 'user_ids' => [], 'starts_at' => now(), 'ends_at' => now()->addDay()]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->deleteAnnouncement($this->supervisor, $adminsOwn->id);
    }

    public function test_the_streamer_directory_lists_the_team_without_pay(): void
    {
        $this->assertTrue(\App\Filament\Pages\StreamerDirectory::canAccess());

        Livewire::test(\App\Filament\Pages\StreamerDirectory::class)
            ->set('status', 'all')
            ->assertOk()
            ->assertSee('Tyler')
            ->assertDontSee('Profit Share')
            ->assertDontSee('20.00');
    }

    public function test_the_supervisor_admin_navigation_keeps_the_streamer_directory_link(): void
    {
        $html = view('filament.components.desktop-mega-nav')->render();

        $this->assertStringContainsString('streamer-directory', $html);
    }

    public function test_supervisor_pages_open_even_when_the_streamer_role_has_a_saved_page_list(): void
    {
        // Production saves an explicit page list for the streamer role; it
        // never names the supervisor's own screens.
        \App\Models\Setting::set('role_visible_nav', json_encode(['streamer' => [\App\Filament\Pages\Shows::class]]));
        \App\Support\NavVisibility::flushMemo();

        $this->get(\App\Filament\Pages\StreamerDirectory::getUrl(panel: 'admin'))->assertOk();
        $this->get(\App\Filament\Pages\WhatnotSheetCheck::getUrl(panel: 'admin'))->assertOk();
    }

    public function test_admins_find_the_streamer_directory_in_the_shows_dropdown(): void
    {
        $admin = User::factory()->create();
        \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
        $admin->assignRole('admin');
        $this->actingAs($admin->fresh());

        $html = view('filament.components.desktop-mega-nav')->render();

        $this->assertStringContainsString('streamer-directory', $html);
        $this->assertDoesNotMatchRegularExpression('/class="vx-mega-trigger[^"]*" href="[^"]*streamer-directory"/', $html);
    }

    public function test_clicking_a_streamer_opens_their_schedule_and_history_without_pay(): void
    {
        $upcoming = Show::create([
            'whatnot_channel_id' => $this->otherShow->whatnot_channel_id, 'title' => 'TYLER FRIDAY NIGHT RIPS',
            'show_date' => \App\Support\BusinessTime::local()->addDays(3)->toDateString(),
        ]);
        $upcoming->streamers()->attach($this->other->id);

        Livewire::test(\App\Filament\Pages\StreamerDirectory::class)
            ->set('status', 'all')
            ->call('openStreamer', $this->other->id)
            ->assertOk()
            ->assertSee('Upcoming (')
            ->assertSee('TYLER FRIDAY NIGHT RIPS')
            ->assertSee('Previous shows')
            ->assertSee('TYLER SUNDAY BREAKS')
            ->assertSee('$5,000.00')   // gross
            ->assertSee('$4,100.00')   // net
            ->assertSee('$1,234.56')   // product cost from the report
            ->assertDontSee('777.77')  // pay
            ->assertDontSee('Profit Share')
            ->call('closeStreamer')
            ->assertDontSee('Upcoming (');
    }

    public function test_a_plain_streamer_gets_none_of_the_supervisor_screens(): void
    {
        $this->actingAs($this->other->user->fresh()->assignRole('streamer'));

        $this->assertFalse(\App\Filament\Pages\StreamerDirectory::canAccess());
        $this->assertFalse(\App\Services\TeamCommunications::canAccess(auth()->user()));
    }
}
