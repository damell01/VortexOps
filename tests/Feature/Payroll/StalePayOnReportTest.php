<?php

namespace Tests\Feature\Payroll;

use App\Filament\Resources\StreamerLogResource\Pages\EditStreamerLogEntry;
use App\Models\Payout;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A draft pay line keeps the figures it was saved with. When the report or
 * Whatnot's earnings come in later, the report page says the line is out of
 * date and what it would be after Recalculate, without changing it.
 */
class StalePayOnReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_draft_line_saved_before_the_report_is_flagged_out_of_date(): void
    {
        $owner = User::factory()->create(['email' => 'dbellcreations@gmail.com']);
        $this->actingAs($owner);
        $channel = WhatnotChannel::create(['name' => 'Vortex Breaks', 'status' => 'active']);
        $show = Show::create(['whatnot_channel_id' => $channel->id, 'title' => 'Giveaway night', 'show_date' => now()->subDays(2)->toDateString(),
            'status' => 'reconciled', 'gross_revenue' => 6317.41, 'whatnot_net' => 5397.19, 'is_operational' => true, 'created_by' => $owner->id]);
        $ty = Streamer::create(['name' => 'Tyler', 'status' => 'active', 'member_type' => 'streamer', 'payout_type' => 'shift_share',
            'hourly_rate' => 22, 'pwe_rate' => 1, 'label_rate' => 1.5, 'payout_percentage' => 30, 'compensation_override_fields' => []]);
        $show->streamers()->attach($ty->id, ['is_primary' => true]);
        $report = StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $ty->id, 'status' => 'admin_approved',
            'approval_status' => 'approved', 'product_cost' => 3414, 'hours_streamed' => 8]);
        $run = WeeklyPayoutBatch::create(['week_start' => now()->subDays(6)->toDateString(), 'week_end' => now()->toDateString(), 'status' => 'draft']);
        // Saved before the report and Whatnot's earnings were in.
        $line = Payout::create(['show_id' => $show->id, 'streamer_id' => $ty->id, 'weekly_payout_batch_id' => $run->id, 'payout_type' => 'shift_share',
            'calculated_payout' => 0, 'gross_show_revenue' => 0, 'owner_fee_deducted' => 0, 'tips_included' => 0, 'status' => 'draft',
            'calculation_notes' => 'Share: ($0.00 net − $0.00 product) = $0.00']);

        Livewire::test(EditStreamerLogEntry::class, ['record' => $report->getRouteKey()])
            ->assertSee('Saved in a draft pay run')
            ->assertSeeHtml('data-vx-pay-out-of-date')
            ->assertSee('Recalculate the draft pay run');

        $this->assertSame(0.0, (float) $line->fresh()->calculated_payout, 'nothing was changed');
    }

    public function test_a_draft_line_on_no_pay_run_says_so_and_what_it_would_be_today(): void
    {
        $owner = User::factory()->create(['email' => 'dbellcreations@gmail.com']);
        $this->actingAs($owner);
        $channel = WhatnotChannel::create(['name' => 'Vortex Breaks', 'status' => 'active']);
        $show = Show::create(['whatnot_channel_id' => $channel->id, 'title' => 'Hourly night', 'show_date' => now()->subDays(2)->toDateString(),
            'status' => 'reconciled', 'gross_revenue' => 100, 'whatnot_net' => 80, 'is_operational' => true, 'created_by' => $owner->id]);
        $ty = Streamer::create(['name' => 'Tyler', 'status' => 'active', 'member_type' => 'streamer', 'payout_type' => 'hourly', 'hourly_rate' => 20, 'compensation_override_fields' => []]);
        $show->streamers()->attach($ty->id, ['is_primary' => true]);
        $report = StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $ty->id, 'status' => 'admin_approved', 'approval_status' => 'approved', 'hours_streamed' => 8]);
        // Saved early, then left on no run.
        Payout::create(['show_id' => $show->id, 'streamer_id' => $ty->id, 'weekly_payout_batch_id' => null, 'payout_type' => 'hourly',
            'calculated_payout' => 0, 'gross_show_revenue' => 0, 'owner_fee_deducted' => 0, 'tips_included' => 0, 'status' => 'draft']);

        Livewire::test(EditStreamerLogEntry::class, ['record' => $report->getRouteKey()])
            ->assertDontSee('Saved in a draft pay run')->assertSee('not on any pay run yet')
            ->assertSeeHtml('data-vx-pay-out-of-date')->assertSee('$160.00')->assertSee('when a pay run for this date is created or recalculated');
    }

    public function test_a_draft_line_that_matches_today_shows_no_notice(): void
    {
        $owner = User::factory()->create(['email' => 'dbellcreations@gmail.com']);
        $this->actingAs($owner);
        $channel = WhatnotChannel::create(['name' => 'Vortex Breaks', 'status' => 'active']);
        $show = Show::create(['whatnot_channel_id' => $channel->id, 'title' => 'Hourly night', 'show_date' => now()->subDays(2)->toDateString(),
            'status' => 'reconciled', 'gross_revenue' => 100, 'whatnot_net' => 80, 'is_operational' => true, 'created_by' => $owner->id]);
        $ty = Streamer::create(['name' => 'Tyler', 'status' => 'active', 'member_type' => 'streamer', 'payout_type' => 'hourly', 'hourly_rate' => 20, 'compensation_override_fields' => []]);
        $show->streamers()->attach($ty->id, ['is_primary' => true]);
        $report = StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $ty->id, 'status' => 'admin_approved', 'approval_status' => 'approved', 'hours_streamed' => 2]);
        $run = WeeklyPayoutBatch::create(['week_start' => now()->subDays(6)->toDateString(), 'week_end' => now()->toDateString(), 'status' => 'draft']);
        Payout::create(['show_id' => $show->id, 'streamer_id' => $ty->id, 'weekly_payout_batch_id' => $run->id, 'payout_type' => 'hourly',
            'calculated_payout' => 40, 'gross_show_revenue' => 100, 'owner_fee_deducted' => 0, 'tips_included' => 0, 'status' => 'draft']);

        Livewire::test(EditStreamerLogEntry::class, ['record' => $report->getRouteKey()])
            ->assertSee('$40.00')->assertDontSeeHtml('data-vx-pay-out-of-date');
    }
}
