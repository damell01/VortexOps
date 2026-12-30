<?php

namespace Tests\Feature\Shows;

use App\Filament\Pages\EndOfStreamForm;
use App\Filament\Resources\ShowResource;
use App\Filament\Resources\StreamerLogResource;
use App\Filament\Resources\StreamerLogResource\Pages\EditStreamerLogEntry;
use App\Models\Payout;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\StreamerLogItem;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use App\Support\NavVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReportItemEditingAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->enableAdminModules();
        foreach (['admin', 'streamer', User::SHOW_SUPERVISOR_ROLE] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Notification::fake();
    }

    public static function staffRoles(): array
    {
        return [['admin'], [User::SHOW_SUPERVISOR_ROLE]];
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create();
        if ($role === User::SHOW_SUPERVISOR_ROLE) {
            $user->assignRole('streamer');
        }
        $user->assignRole($role);
        // An older role allow-list contains the Shows page but predates both
        // report workflow destinations. It is not an explicit Hide or Read-only.
        NavVisibility::setVisibleForRole($role, [ShowResource::class]);
        return $user->fresh();
    }

    private function filedReport(string $status = 'admin_approved'): array
    {
        $streamerUser = User::factory()->create();
        $streamerUser->assignRole('streamer');
        $streamer = Streamer::updateOrCreate(['user_id' => $streamerUser->id], [
            'name' => 'Report fixture streamer', 'status' => 'active', 'payout_type' => 'hourly', 'hourly_rate' => 15,
        ]);
        $channel = WhatnotChannel::create(['name' => 'Permission fixture channel', 'status' => 'active']);
        $show = Show::create(['whatnot_channel_id' => $channel->id, 'title' => 'Permission fixture show',
            'show_date' => now()->subDay()->toDateString(), 'status' => 'reconciled']);
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);
        $approved = $status === 'admin_approved';
        $entry = StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => $status,
            'approval_status' => $approved ? 'approved' : 'pending_approval',
            'submitted_at' => $approved ? now()->subHours(4) : now(),
            'locked_at' => $approved ? now()->subHours(2) : null,
            'notes' => 'Original report note', 'hours_streamed' => 2, 'product_cost' => 10,
            'profit_share_amount' => 12.34]);
        $line = StreamerLogItem::create(['streamer_log_entry_id' => $entry->id, 'item_name' => 'Fixture manual item',
            'quantity' => 2, 'unit_cost' => 5, 'disposition' => 'sold']);
        return [$show, $entry, $line, $streamerUser->fresh()];
    }

    #[DataProvider('staffRoles')]
    public function test_staff_can_view_and_save_report_then_explicitly_reopen_and_edit_its_items(string $role): void
    {
        [$show, $entry, $line] = $this->filedReport();
        $staff = $this->staff($role);
        $this->actingAs($staff);
        $this->assertFalse($staff->isOwner());
        $this->assertFalse($staff->hasRole('super_admin'));
        $this->get(StreamerLogResource::getUrl('edit', ['record' => $entry], panel: 'admin'))
            ->assertOk()->assertSee('Open item editor');
        Livewire::test(EditStreamerLogEntry::class, ['record' => $entry->getRouteKey()])
            ->fillForm(['notes' => 'Staff reviewed note'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Staff reviewed note', $entry->fresh()->notes);
        $this->assertEquals(12.34, (float) $entry->fresh()->profit_share_amount);

        $url = EndOfStreamForm::getUrl(['showId' => $show->id], panel: 'admin');
        $this->get($url)->assertOk()->assertSee('Reopen for Editing');
        $page = Livewire::test(EndOfStreamForm::class, ['showId' => (string) $show->id]);
        $page->assertOk()->assertSee('Report is read-only')->assertSee('Reopen for Editing');
        $this->assertSame('admin_approved', $entry->fresh()->status);
        $page->call('reopenItemReport')->assertOk()->assertDontSee('Report is read-only');
        $this->assertSame('changes_requested', $entry->fresh()->status);
        $this->assertSame(2, (int) $line->fresh()->quantity);
        $page->call('setLineQuantity', $line->id, 3)->assertOk();
        $this->assertSame(3, (int) $line->fresh()->quantity);
        $this->assertEquals(15, $entry->fresh()->product_cost);
    }

    #[DataProvider('staffRoles')]
    public function test_staff_cannot_reopen_or_change_items_when_pay_is_finalized(string $role): void
    {
        [$show, $entry, $line] = $this->filedReport();
        $staff = $this->staff($role);
        $batch = WeeklyPayoutBatch::create(['week_start'=>now()->startOfWeek(),'week_end'=>now()->endOfWeek(),'status'=>'finalized']);
        Payout::create(['show_id'=>$show->id,'streamer_id'=>$entry->streamer_id,
            'whatnot_channel_id'=>$show->whatnot_channel_id,'payout_type'=>'hourly','calculated_payout'=>30,
            'status'=>'draft','weekly_payout_batch_id'=>$batch->id]);
        $this->actingAs($staff);
        Livewire::test(EndOfStreamForm::class, ['showId' => (string) $show->id])
            ->assertSee('Items cannot be changed because pay for this show is already finalized or submitted.')
            ->assertDontSee('Reopen for Editing')->call('reopenItemReport')->assertForbidden();
        Livewire::test(EndOfStreamForm::class, ['showId' => (string) $show->id])
            ->call('setLineQuantity', $line->id, 99)->assertForbidden();
        $this->assertSame('admin_approved', $entry->fresh()->status);
        $this->assertSame(2, (int) $line->fresh()->quantity);
    }

    public function test_staff_reopen_available_for_submitted_report_still_in_streamers_window_and_keeps_posted_quantity_until_edit(): void
    {
        [$show, $entry, $line] = $this->filedReport('streamer_reviewed');
        $line->update(['deducted_quantity' => 2]);
        $this->actingAs($this->staff('admin'));
        $page = Livewire::test(EndOfStreamForm::class, ['showId' => (string) $show->id]);
        $page->assertSee('Reopen for Editing')->call('reopenItemReport')->assertOk();
        $this->assertSame('changes_requested', $entry->fresh()->status);
        $this->assertSame(2, (int) $line->fresh()->deducted_quantity);
        $this->assertSame(2, (int) $line->fresh()->quantity);
    }

    public function test_streamer_cannot_reopen_own_filed_report_or_open_someone_elses_report(): void
    {
        [$show, $entry, $line, $streamer] = $this->filedReport();
        $this->actingAs($streamer);
        Livewire::test(EndOfStreamForm::class, ['showId' => (string) $show->id])->assertDontSee('Reopen for Editing')
            ->call('reopenItemReport')->assertForbidden();
        $other = User::factory()->create()->assignRole('streamer');
        $this->actingAs($other->fresh());
        $this->get(EndOfStreamForm::getUrl(['showId' => $show->id], panel: 'admin'))->assertForbidden();
        $this->assertSame('admin_approved', $entry->fresh()->status);
        $this->assertSame(2, (int) $line->fresh()->quantity);
    }

    public function test_explicit_admin_readonly_or_hidden_item_permission_is_not_overridden(): void
    {
        [$show, $entry, $line] = $this->filedReport();
        $this->actingAs($this->staff('admin'));
        NavVisibility::setReadonlyForRole('admin', [EndOfStreamForm::class]);
        Livewire::test(EndOfStreamForm::class, ['showId' => (string) $show->id])
            ->assertSee('Your role has read-only access to this report.')->assertDontSee('Reopen for Editing')
            ->call('reopenItemReport')->assertForbidden();
        NavVisibility::setHiddenForRole('admin', [EndOfStreamForm::class]);
        $this->get(EndOfStreamForm::getUrl(['showId' => $show->id], panel: 'admin'))->assertForbidden();
        $this->assertSame(2, (int) $line->fresh()->quantity);
    }
}
