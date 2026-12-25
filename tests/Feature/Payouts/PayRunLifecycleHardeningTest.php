<?php

namespace Tests\Feature\Payouts;

use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use App\Services\PayRunAutomationService;
use App\Services\PayRunReadinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayRunLifecycleHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private WhatnotChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->channel = WhatnotChannel::create(['name' => 'Breaks', 'status' => 'active']);
    }

    public function test_payroll_admin_can_undo_finalization_and_refinalize_without_counting_pay_twice(): void
    {
        $this->user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        $this->user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('Update:WeeklyPayoutBatch', 'web'));
        $this->assertFalse($this->user->isOwner());
        $streamer = $this->makeStreamer();
        $run = WeeklyPayoutBatch::create([
            'week_start' => now()->startOfWeek()->toDateString(),
            'week_end' => now()->endOfWeek()->toDateString(),
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);
        $line = $run->payouts()->create([
            'streamer_id' => $streamer->id,
            'payout_type' => 'hourly',
            'status' => 'draft',
            'calculated_payout' => 100,
        ]);

        $service = app(\App\Services\PayoutService::class);
        $service->finalizeBatch($run);
        $this->assertEquals(100, $streamer->fresh()->total_earnings_due);

        $service->undoFinalization($run, 'Wrong pay period');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('draft', $line->fresh()->status);
        $this->assertEquals(0, $streamer->fresh()->total_earnings_due);
        $this->assertDatabaseMissing('pay_run_report_snapshots', ['weekly_payout_batch_id' => $run->id]);

        $service->finalizeBatch($run->fresh());
        $this->assertEquals(100, $streamer->fresh()->total_earnings_due);
        $this->assertDatabaseHas('pay_run_report_snapshots', ['weekly_payout_batch_id' => $run->id, 'stage' => 'finalized']);
    }

    public function test_reopening_restores_loan_and_refinalization_deducts_once(): void
    {
        $this->user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        $this->user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('Update:WeeklyPayoutBatch', 'web'));
        $streamer = $this->makeStreamer();
        $loan = \App\Models\StreamerLoan::create([
            'streamer_id' => $streamer->id, 'label' => 'Advance',
            'original_amount' => 100, 'remaining_balance' => 100,
            'weekly_repayment' => 25, 'repayment_frequency' => 'weekly',
            'deduct_from_payout' => true, 'status' => 'active',
        ]);
        $run = WeeklyPayoutBatch::create([
            'week_start' => now()->startOfWeek()->toDateString(),
            'week_end' => now()->endOfWeek()->toDateString(),
            'status' => 'draft', 'created_by' => $this->user->id,
        ]);
        $line = $run->payouts()->create([
            'streamer_id' => $streamer->id, 'payout_type' => 'hourly',
            'status' => 'draft', 'calculated_payout' => 100,
        ]);
        $service = app(\App\Services\PayoutService::class);
        $service->finalizeBatch($run);
        $this->assertEquals(75, $loan->fresh()->remaining_balance);
        $this->assertEquals(75, $line->fresh()->calculated_payout);
        $this->assertCount(1, $loan->payments()->get());
        $service->undoFinalization($run->fresh(), 'Correct payroll');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertEquals(100, $loan->fresh()->remaining_balance);
        $this->assertNull($loan->fresh()->last_repayment_period);
        $this->assertEquals(100, $line->fresh()->calculated_payout);
        $this->assertEquals(0, $line->fresh()->loan_repayment_deducted);
        $this->assertEquals(0, $streamer->fresh()->total_earnings_due);
        $this->assertCount(0, $loan->payments()->get());
        $service->finalizeBatch($run->fresh());
        $this->assertEquals(75, $loan->fresh()->remaining_balance);
        $this->assertEquals(75, $streamer->fresh()->total_earnings_due);
        $this->assertCount(1, $loan->payments()->get());
    }

    public function test_legacy_payroll_reopens_without_posting_audit_and_deducts_once(): void
    {
        $this->user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        $this->user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('Update:WeeklyPayoutBatch', 'web'));
        $streamer = $this->makeStreamer();
        $loan = \App\Models\StreamerLoan::create([
            'streamer_id' => $streamer->id, 'label' => 'Advance',
            'original_amount' => 100, 'remaining_balance' => 100,
            'weekly_repayment' => 25, 'repayment_frequency' => 'weekly',
            'deduct_from_payout' => true, 'status' => 'active',
        ]);
        $run = WeeklyPayoutBatch::create([
            'week_start' => now()->startOfWeek()->toDateString(),
            'week_end' => now()->endOfWeek()->toDateString(),
            'status' => 'draft', 'created_by' => $this->user->id,
        ]);
        $line = $run->payouts()->create([
            'streamer_id' => $streamer->id, 'payout_type' => 'hourly',
            'status' => 'draft', 'calculated_payout' => 100,
        ]);
        $service = app(\App\Services\PayoutService::class);
        $service->finalizeBatch($run);
        $this->assertEquals(75, $loan->fresh()->remaining_balance);
        $this->assertEquals(75, $line->fresh()->calculated_payout);
        $this->assertCount(1, $loan->payments()->get());
        \Spatie\Activitylog\Models\Activity::query()->where('log_name', 'pay_run')
            ->where('description', 'Payroll loan repayment posted')->delete();
        $service->undoFinalization($run->fresh(), 'Correct legacy payroll');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertEquals(100, $loan->fresh()->remaining_balance);
        $this->assertNull($loan->fresh()->last_repayment_period);
        $this->assertEquals(100, $line->fresh()->calculated_payout);
        $this->assertEquals(0, $line->fresh()->loan_repayment_deducted);
        $this->assertEquals(0, $streamer->fresh()->total_earnings_due);
        $this->assertCount(0, $loan->payments()->get());
        $service->finalizeBatch($run->fresh());
        $this->assertEquals(75, $loan->fresh()->remaining_balance);
        $this->assertEquals(75, $streamer->fresh()->total_earnings_due);
        $this->assertCount(1, $loan->payments()->get());
    }

    public function test_legacy_payroll_with_missing_period_preserves_postings_and_refinalizes(): void
    {
        $this->user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        $this->user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('Update:WeeklyPayoutBatch', 'web'));
        $streamer = $this->makeStreamer();
        $loan = \App\Models\StreamerLoan::create([
            'streamer_id' => $streamer->id, 'label' => 'Advance',
            'original_amount' => 100, 'remaining_balance' => 100,
            'weekly_repayment' => 25, 'repayment_frequency' => 'weekly',
            'deduct_from_payout' => true, 'status' => 'active',
        ]);
        $run = WeeklyPayoutBatch::create([
            'week_start' => now()->startOfWeek()->toDateString(),
            'week_end' => now()->endOfWeek()->toDateString(),
            'status' => 'draft', 'created_by' => $this->user->id,
        ]);
        $line = $run->payouts()->create([
            'streamer_id' => $streamer->id, 'payout_type' => 'hourly',
            'status' => 'draft', 'calculated_payout' => 100,
        ]);
        $service = app(\App\Services\PayoutService::class);
        $service->finalizeBatch($run);
        $this->assertEquals(75, $loan->fresh()->remaining_balance);
        $this->assertEquals(75, $line->fresh()->calculated_payout);
        $this->assertCount(1, $loan->payments()->get());
        \Spatie\Activitylog\Models\Activity::query()->where('log_name', 'pay_run')
            ->where('description', 'Payroll loan repayment posted')->delete();
        $loan->update(['last_repayment_period' => null]);
        $service->undoFinalization($run->fresh(), 'Correct legacy payroll with missing period');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertEquals(75, $loan->fresh()->remaining_balance);
        $this->assertEquals(25, $line->fresh()->loan_repayment_deducted);
        $this->assertCount(1, $loan->payments()->get());
        $line->fresh()->update(['calculated_payout' => 85]);
        $service->finalizeBatch($run->fresh());
        $this->assertSame('finalized', $run->fresh()->status);
        $this->assertEquals(75, $loan->fresh()->remaining_balance);
        $this->assertEquals(85, $streamer->fresh()->total_earnings_due);
        $this->assertCount(1, $loan->payments()->get());
    }

    public function test_overlapping_pay_runs_are_rejected(): void
    {
        $start = now()->startOfWeek();

        WeeklyPayoutBatch::create([
            'week_start' => $start->toDateString(),
            'week_end' => $start->copy()->endOfWeek()->toDateString(),
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/overlaps Pay Run/');

        WeeklyPayoutBatch::create([
            'week_start' => $start->copy()->addDays(2)->toDateString(),
            'week_end' => $start->copy()->addWeek()->toDateString(),
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);
    }

    public function test_draft_includes_aired_blocked_shows_with_warnings(): void
    {
        $streamer = $this->makeStreamer();
        $ready = $this->makeShow('Ready Show');
        $blocked = $this->makeShow('Blocked Show');

        $ready->streamers()->attach($streamer->id, ['is_primary' => true]);
        $blocked->streamers()->attach($streamer->id, ['is_primary' => true]);

        $this->approveReport($ready, $streamer);
        // Blocked Show intentionally has no End of Stream report.

        $result = app(PayRunAutomationService::class)->syncWeek(\App\Support\BusinessTime::local());
        $batch = $result['batch'];

        $this->assertTrue($batch->payouts()->where('show_id', $ready->id)->exists());
        // The draft is where numbers get checked: a show that aired is
        // calculated even while it still has warnings.
        $this->assertTrue($batch->payouts()->where('show_id', $blocked->id)->exists());
        $this->assertTrue(collect($result['warnings'])->contains(fn (string $warning) => str_contains($warning, 'Blocked Show')));
        $this->assertNotSame([], app(PayRunReadinessService::class)->problems($batch->fresh()));
    }

    public function test_draft_leaves_out_blocked_shows_that_have_not_aired(): void
    {
        $streamer = $this->makeStreamer();
        $future = $this->makeShow('Future Show');
        $future->update(['show_date' => \App\Support\BusinessTime::local()->addDay()->toDateString()]);
        $future->streamers()->attach($streamer->id, ['is_primary' => true]);

        $result = app(PayRunAutomationService::class)->syncWeek(\App\Support\BusinessTime::local()->addDay());
        $batch = $result['batch'];

        $this->assertFalse($batch->payouts()->where('show_id', $future->id)->exists());
    }

    public function test_recalculation_keeps_show_that_became_blocked(): void
    {
        $streamer = $this->makeStreamer();
        $show = $this->makeShow('Changed Show');
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);
        $report = $this->approveReport($show, $streamer);

        $first = app(PayRunAutomationService::class)->syncWeek(\App\Support\BusinessTime::local());
        $batch = $first['batch'];
        $payout = $batch->payouts()->where('show_id', $show->id)->firstOrFail();

        $report->update([
            'status' => 'changes_requested',
            'approval_status' => 'rejected',
        ]);

        $second = app(PayRunAutomationService::class)->syncWeek(\App\Support\BusinessTime::local());

        $this->assertSame(0, $second['payouts_detached']);
        $this->assertSame($batch->id, $payout->fresh()->weekly_payout_batch_id);
        $this->assertTrue(collect($second['warnings'])->contains(fn (string $warning) => str_contains($warning, 'Changed Show')));
    }

    public function test_source_change_after_calculation_marks_draft_run_stale(): void
    {
        $streamer = $this->makeStreamer();
        $show = $this->makeShow('Freshness Show');
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);
        $report = $this->approveReport($show, $streamer);

        $result = app(PayRunAutomationService::class)->syncWeek(\App\Support\BusinessTime::local());
        $batch = $result['batch'];

        $this->assertSame([], app(PayRunReadinessService::class)->problems($batch));

        // Ensure the source timestamp is later than the calculated payout.
        $report->forceFill(['updated_at' => now()->addSecond()])->saveQuietly();

        $problems = app(PayRunReadinessService::class)->problems($batch->fresh());

        $this->assertTrue(collect($problems)->contains(
            fn (string $problem) => str_contains($problem, 'payout is stale')
        ));
    }

    public function test_resolve_blockers_groups_open_items_by_show(): void
    {
        $streamer = $this->makeStreamer();
        $ready = $this->makeShow('Ready Show');
        $blocked = $this->makeShow('Blocked Show');
        $ready->streamers()->attach($streamer->id, ['is_primary' => true]);
        $blocked->streamers()->attach($streamer->id, ['is_primary' => true]);
        $this->approveReport($ready, $streamer);

        $batch = app(PayRunAutomationService::class)->syncWeek(\App\Support\BusinessTime::local())['batch']->fresh();
        $breakdown = app(PayRunReadinessService::class)->breakdown($batch);

        $cards = collect($breakdown['shows']);
        $this->assertSame([$blocked->id], $cards->pluck('show.id')->all());
        $this->assertNotSame([], $cards->first()['issues']);
        $this->assertStringNotContainsString('Blocked Show —', implode(' ', $cards->first()['issues']));
        // Every problem lands on a card or in the pay-run list — none are lost.
        $this->assertSame(
            count(app(PayRunReadinessService::class)->problems($batch)),
            $cards->sum(fn ($card) => count($card['issues'])) + count($breakdown['general']),
        );
    }

    public function test_resolve_blockers_keeps_same_titled_shows_apart(): void
    {
        $streamer = $this->makeStreamer();
        $filed = $this->makeShow('Claims w/ Brandon');
        $unfiled = $this->makeShow('Claims w/ Brandon');
        $filed->streamers()->attach($streamer->id, ['is_primary' => true]);
        $unfiled->streamers()->attach($streamer->id, ['is_primary' => true]);
        $this->approveReport($filed, $streamer);

        $batch = app(PayRunAutomationService::class)->syncWeek(\App\Support\BusinessTime::local())['batch']->fresh();
        $cards = collect(app(PayRunReadinessService::class)->breakdown($batch)['shows'])->keyBy('show.id');

        // The approved show does not inherit the other show's missing report.
        $this->assertFalse($cards->has($filed->id) && collect($cards[$filed->id]['issues'])->contains(fn ($i) => str_contains($i, 'no show report')));
        $this->assertTrue(collect($cards[$unfiled->id]['issues'])->contains(fn ($i) => str_contains($i, 'no show report')));
    }

    public function test_resolve_blockers_modal_lists_blocked_shows_as_cards_on_the_pay_run(): void
    {
        $owner = User::factory()->create(['email' => 'dbellcreations@gmail.com']);
        $this->actingAs($owner);
        $streamer = $this->makeStreamer();
        $blocked = $this->makeShow('Blocked Show');
        $blocked->streamers()->attach($streamer->id, ['is_primary' => true]);
        $batch = app(PayRunAutomationService::class)->syncWeek(\App\Support\BusinessTime::local())['batch'];

        $page = \Livewire\Livewire::test(\App\Filament\Resources\WeeklyPayoutBatchResource\Pages\ViewWeeklyPayoutBatch::class, ['record' => $batch->id])
            ->call('mountAction', 'resolve_blockers')
            ->assertActionMounted('resolve_blockers');
        // Livewire 4 sends the modal as a partial rather than replacing the page HTML.
        $modal = implode('', $page->effects['partials'] ?? []);
        $this->assertStringContainsString('vx-rb-card', $modal);
        $this->assertStringContainsString('Blocked Show', $modal);
        $this->assertStringContainsString('Recalculate show', $modal);

        $page->call('recalculateBlockedShow', $blocked->id)->assertHasNoErrors();

        $this->assertTrue($batch->payouts()->where('show_id', $blocked->id)->exists());
    }

    private function makeShow(string $title): Show
    {
        return Show::create([
            'whatnot_channel_id' => $this->channel->id,
            'title' => $title,
            'show_date' => \App\Support\BusinessTime::local()->toDateString(),
            'gross_revenue' => 500,
            'whatnot_net' => 450,
            'tips' => 0,
            'units_sold' => 10,
            'show_duration' => 60,
            'status' => 'reconciled',
            'created_by' => $this->user->id,
        ]);
    }

    private function makeStreamer(): Streamer
    {
        return Streamer::create([
            'name' => 'Test Streamer',
            'status' => 'active',
            'payout_type' => 'profit_share',
            'payout_cadence' => 'weekly',
            'payout_percentage' => 30,
            'include_tips' => false,
        ]);
    }

    private function approveReport(Show $show, Streamer $streamer): StreamerLogEntry
    {
        return StreamerLogEntry::create([
            'show_id' => $show->id,
            'streamer_id' => $streamer->id,
            'status' => 'admin_approved',
            'approval_status' => 'approved',
            'submitted_at' => now(),
            'reviewed_at' => now(),
            'product_cost' => 100,
            'gross_revenue' => 500,
            'hours_streamed' => 1,
            'hours_review' => 'report', // settled on Time & Attendance
        ]);
    }
}
