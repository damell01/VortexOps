<?php

namespace Tests\Feature\Payroll;

use App\Filament\Resources\ShowResource;
use App\Filament\Resources\StreamerLogResource;
use App\Filament\Resources\WeeklyPayoutBatchResource\Pages\ViewWeeklyPayoutBatch;
use App\Models\{Payout, Show, Streamer, User, WeeklyPayoutBatch, WhatnotChannel};
use App\Services\PayoutService;
use App\Support\{ChannelContext, PayRunRecordLinks};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class PayRunPreviewLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_links_to_actual_scoped_show_and_report_without_changing_payouts(): void
    {
        $this->enableAdminModules();
        $owner = User::factory()->create(['email' => config('app.owner_email')]);
        $this->actingAs($owner);
        $channel = WhatnotChannel::create(['name' => 'Preview channel', 'status' => 'active']);
        $other = WhatnotChannel::create(['name' => 'Other preview channel', 'status' => 'active']);
        $person = Streamer::create(['name' => 'Preview streamer', 'status' => 'active']);
        $run = WeeklyPayoutBatch::create(['week_start' => '2026-10-19', 'week_end' => '2026-10-25', 'status' => 'draft', 'created_by' => $owner->id]);
        $show = Show::create(['title' => 'Review this exact show', 'show_date' => '2026-10-21', 'whatnot_channel_id' => $channel->id, 'created_by' => $owner->id, 'status' => 'draft']);
        $show->streamers()->attach($person);
        $reportId = DB::table('streamer_log_entries')->insertGetId(['show_id' => $show->id, 'streamer_id' => $person->id, 'status' => 'draft', 'hours_streamed' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $line = Payout::create(['show_id' => $show->id, 'streamer_id' => $person->id, 'weekly_payout_batch_id' => $run->id, 'payout_type' => 'hourly', 'calculated_payout' => 40, 'status' => 'draft']);
        Payout::create(['streamer_id' => $person->id, 'weekly_payout_batch_id' => $run->id, 'payout_type' => 'hourly', 'calculated_payout' => 10, 'status' => 'draft']);
        $run->recalculateTotal();
        $showUrl = ShowResource::getUrl('view', ['record' => $show], panel: 'admin');
        $reportUrl = StreamerLogResource::getUrl('edit', ['record' => $reportId], panel: 'admin');

        $page = Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->id]);
        $page->assertSee('Review this exact show')->assertSeeHtml('data-vx-pay-run-show-link')->assertSeeHtml('data-vx-pay-run-report-link');
        $lines = $run->payouts()->with('show.streamerLogEntry')->get();
        $preview = view('filament.payout-preview', ['preview' => app(PayoutService::class)->previewFinalization($run), 'payoutLines' => $lines])->render();
        $this->assertStringContainsString(e($showUrl), $preview);
        $this->assertStringContainsString(e($reportUrl), $preview);
        $this->assertStringContainsString('General payroll', $preview);
        $this->assertSame(1, substr_count($preview, 'data-vx-pay-run-show-link'));
        $this->assertSame(1, substr_count($preview, 'data-vx-pay-run-report-link'));
        $this->assertSame('40.00', $line->fresh()->calculated_payout);
        $this->assertSame('50.00', $run->fresh()->total_payout);

        // An explicit channel selection must not generate a link to a route
        // that resource scoping would refuse; the historical title remains.
        ChannelContext::setActive($other->id);
        $this->assertSame([], PayRunRecordLinks::forLines($lines));
        ChannelContext::setActive(null);
    }
}
