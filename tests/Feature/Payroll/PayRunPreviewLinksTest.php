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
        // The focused PHP report workflow does not build frontend assets.
        $this->withoutVite();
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
        // Livewire 4 transmits the action modal as a partial (not in the main page HTML).
        $page->call('mountAction', 'preview')->assertActionMounted('preview');
        $modal = implode('', $page->effects['partials'] ?? []);
        $this->assertStringContainsString('Pay breakdown', $modal);
        $this->assertStringContainsString('Review this exact show', $modal);
        $this->assertStringContainsString(e($showUrl), $modal);
        $this->assertStringContainsString(e($reportUrl), $modal);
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
        $this->get($showUrl)->assertOk();
        $this->get($reportUrl)->assertOk();
    }
    public function test_personal_breakdown_only_splits_wages_when_recorded_snapshot_reconciles(): void
    {
        $wages = new Payout(['payout_type' => 'show_hours', 'calculated_payout' => 437, 'hours_worked' => 7.5, 'pwe_count' => 66, 'label_count' => 144, 'loan_repayment_deducted' => 0, 'ledger_charges_deducted' => 10]);
        $wages->forceFill(['compensation_snapshot' => ['effective' => ['payout_type'=>'shift_share','hourly_rate'=>22,'pwe_rate'=>1,'label_rate'=>1.5]]]);
        $share = new Payout(['payout_type'=>'shift_share','calculated_payout'=>1152.56,'tips_included'=>30,'burden_amount'=>250]);
        $allowance = new Payout(['payout_type'=>'weekly_burden_allowance','calculated_payout'=>250]);
        $legacy = new Payout(['payout_type'=>'show_hours','calculated_payout'=>20]);
        $totals = \App\Support\PayRunPersonalBreakdown::forLines(collect([$wages,$share,$allowance,$legacy]));
        $this->assertEqualsWithDelta(165, $totals['hourly'], .001);
        $this->assertEqualsWithDelta(282, $totals['shipping'], .001);
        $this->assertEqualsWithDelta(1122.56, $totals['share'], .001);
        $this->assertEqualsWithDelta(250, $totals['allowance'], .001);
        $this->assertEqualsWithDelta(250, $totals['basis_burden'], .001);
        $this->assertEqualsWithDelta(30, $totals['tips'], .001);
        $this->assertEqualsWithDelta(10, $totals['ledger'], .001);
        $this->assertEqualsWithDelta(20, $totals['combined'], .001);
        $this->assertEqualsWithDelta(1859.56, $totals['recorded'], .001);
    }

}
