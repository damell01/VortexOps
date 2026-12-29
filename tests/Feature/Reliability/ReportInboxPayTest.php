<?php

namespace Tests\Feature\Reliability;

use App\Filament\Resources\StreamerLogResource\Pages\ListStreamerLogEntries;
use App\Models\Payout;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Services\PayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The inbox shows what each streamer earns from the show they reported. */
class ReportInboxPayTest extends TestCase
{
    use RefreshDatabase;

    private function report(string $status = 'streamer_reviewed'): StreamerLogEntry
    {
        $streamer = Streamer::create(['name' => 'Tyler Share', 'status' => 'active', 'payout_type' => 'profit_share', 'payout_percentage' => 10]);
        $show = Show::create(['title' => 'Inbox Pay Show', 'show_date' => now()->subDay()->toDateString(), 'gross_revenue' => 1200, 'completed_earnings' => 1000]);
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);

        return StreamerLogEntry::create([
            'show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => $status,
            'product_cost' => 200, 'hours_streamed' => 0, 'number_of_shipments' => 0, 'submitted_at' => now(),
        ]);
    }

    private function owner(): void
    {
        $this->enableAdminModules();
        $this->actingAs(User::firstWhere('email', config('app.owner_email')) ?? User::factory()->create(['email' => config('app.owner_email')]));
    }

    public function test_an_unpaid_report_shows_the_profit_share_it_would_earn(): void
    {
        $this->owner();
        $entry = $this->report()->load(['show.streamers', 'show.channel', 'streamer']);

        // ($1,000 completed earnings − $200 product cost) × 10%, with no hours or shipments to burden it.
        $pay = app(PayoutService::class)->payForReport($entry);
        $this->assertSame('estimate', $pay['state']);
        $this->assertEqualsWithDelta(80.0, $pay['amount'], 0.001);
        $this->assertSame(0, Payout::count(), 'previewing pay must not create a payout');
    }

    public function test_pay_already_on_a_run_is_read_back_rather_than_recalculated(): void
    {
        $this->owner();
        $entry = $this->report('admin_approved');
        Payout::create(['show_id' => $entry->show_id, 'streamer_id' => $entry->streamer_id, 'payout_type' => 'profit_share', 'calculated_payout' => 75.5, 'status' => 'paid']);

        $pay = app(PayoutService::class)->payForReport($entry->load(['show.streamers', 'show.channel', 'streamer']));
        $this->assertSame('paid', $pay['state']);
        $this->assertEqualsWithDelta(75.5, $pay['amount'], 0.001);
    }

    public function test_a_draft_line_on_no_pay_run_is_worked_out_fresh_not_read_back(): void
    {
        $this->owner();
        $entry = $this->report();
        // Saved before the show's numbers came in, and never put on a run.
        Payout::create(['show_id' => $entry->show_id, 'streamer_id' => $entry->streamer_id, 'payout_type' => 'profit_share', 'calculated_payout' => 0, 'status' => 'draft']);

        $pay = app(PayoutService::class)->payForReport($entry->load(['show.streamers', 'show.channel', 'streamer']));
        $this->assertSame('estimate', $pay['state']);
        $this->assertEqualsWithDelta(80.0, $pay['amount'], 0.001);
    }

    public function test_a_draft_line_on_a_draft_pay_run_is_read_back(): void
    {
        $this->owner();
        $entry = $this->report();
        $run = \App\Models\WeeklyPayoutBatch::create(['week_start' => now()->startOfWeek(), 'week_end' => now()->endOfWeek(), 'status' => 'draft']);
        Payout::create(['show_id' => $entry->show_id, 'streamer_id' => $entry->streamer_id, 'payout_type' => 'profit_share', 'calculated_payout' => 64, 'status' => 'draft', 'weekly_payout_batch_id' => $run->id]);

        $pay = app(PayoutService::class)->payForReport($entry->load(['show.streamers', 'show.channel', 'streamer']));
        $this->assertSame('draft', $pay['state']);
        $this->assertEqualsWithDelta(64.0, $pay['amount'], 0.001);
    }

    public function test_the_inbox_lists_the_report_with_its_pay_and_a_way_to_the_next_review(): void
    {
        $this->owner();
        $this->report();

        Livewire::test(ListStreamerLogEntries::class)
            ->call('loadTable')
            ->assertOk()
            ->assertSee('Inbox Pay Show')
            ->assertSee('Needs review')
            ->assertSee('Est. pay')
            ->assertSee('$80.00')
            ->assertSee('1 ready')
            ->assertSee('Review next')
            ->assertSee('Admin review required');
    }

    public function test_an_admin_sees_what_a_report_is_missing(): void
    {
        $this->owner();
        $entry = $this->report();
        $entry->update(['hours_streamed' => null]);
        $entry->show->update(['gross_revenue' => 0, 'whatnot_net' => 0, 'completed_earnings' => null]);
        \App\Models\StreamerLogItem::create(['streamer_log_entry_id' => $entry->id, 'item_name' => 'Hand-typed slab', 'quantity' => 1, 'disposition' => 'sold']);

        Livewire::test(ListStreamerLogEntries::class)
            ->call('loadTable')
            ->assertSee('Missing:')
            ->assertSee('Whatnot earnings not imported')
            ->assertSee('Hours worked missing')
            ->assertSee('1 item has no cost');
    }

    public function test_a_complete_report_shows_no_missing_warning(): void
    {
        $this->owner();
        $entry = $this->report();
        \App\Models\StreamerLogItem::create(['streamer_log_entry_id' => $entry->id, 'item_name' => 'Costed box', 'quantity' => 1, 'disposition' => 'sold', 'unit_cost' => 20]);

        $this->assertSame([], \App\Filament\Resources\StreamerLogResource::missingInfo(
            $entry->load(['show.streamers', 'show.channel', 'streamer'])->loadCount(['items', 'items as uncosted_items_count' => fn ($q) => $q->whereNull('inventory_item_id')->whereNull('unit_cost')])
        ));
    }

    public function test_the_csv_carries_the_pay_column(): void
    {
        $this->owner();
        $this->report();

        $response = Livewire::test(ListStreamerLogEntries::class)->call('loadTable')->callAction('export_csv');
        $response->assertFileDownloaded('show-reports-' . now()->format('Y-m-d') . '.csv');
    }

    private function pendingWhatnotReport(float $cost = 200, bool $approve = true): StreamerLogEntry
    {
        $this->owner();
        \Illuminate\Support\Facades\Notification::fake();
        app()->detectEnvironment(fn () => 'production');
        config()->set('services.whatnot_seller.apply_enabled', true);
        config()->set('services.whatnot_seller.live_requests_enabled', true);
        config()->set('services.whatnot_seller.contract_verified', true);
        $channel = \App\Models\WhatnotChannel::create(['name'=>'Late earnings channel','whatnot_username'=>'late-earnings-fixture','status'=>'active']);
        $member = Streamer::create(['name'=>'Late Pay Fixture','status'=>'active','payout_type'=>'profit_share','payout_percentage'=>10]);
        $show = Show::withoutEvents(fn () => Show::create([
            'title'=>'Late Analytics Fixture','whatnot_channel_id'=>$channel->id,
            'whatnot_show_id'=>'086df56b-c77d-436d-bff5-5ac154016aac',
            'show_date'=>now()->subDay()->toDateString(), 'import_source'=>'auto_whatnot',
            'gross_revenue'=>0,'whatnot_net'=>0,'completed_earnings'=>null,
            'status'=>'reconciled','is_operational'=>true,
        ]));
        $show->streamers()->attach($member->id,['is_primary'=>true]);
        $report = StreamerLogEntry::create([
            'show_id'=>$show->id,'streamer_id'=>$member->id,'status'=>$approve ? 'streamer_reviewed' : 'pending',
            'gross_revenue'=>0,'product_cost'=>$cost,'hours_streamed'=>0,'number_of_shipments'=>0,
            'submitted_at'=>$approve ? now() : null,
        ]);
        if ($approve) $report->approveByAdmin();

        return $report->fresh();
    }

    private function importAnalytics(StreamerLogEntry $entry, array $amounts): array
    {
        $show = $entry->show;
        $analytics = [
            'show_id'=>$show->whatnot_show_id,'calculation_status'=>'GENERATED',
            'stream_minutes'=>60,'buyers_count'=>10,'total_views'=>50,
        ];
        foreach ($amounts as $name=>$value) $analytics[$name] = ['currency'=>'USD','amount'=>$value];
        return app(\App\Services\WhatnotApiShowAnalyticsApplier::class)->apply($show->whatnot_channel_id,$analytics,dryRun:false);
    }

    public function test_approved_report_updates_on_actual_api_import_without_reapproval_or_creating_pay(): void
    {
        $entry = $this->pendingWhatnotReport();
        $locked = $entry->locked_at;
        $pay = app(PayoutService::class);
        $this->assertNull($pay->payForReport($entry));
        $this->assertNull($entry->currentReportSales());

        // Generated gross only is not proof of a zero net figure.
        $this->importAnalytics($entry, ['sales'=>'1200.00']);
        $this->assertSame('partial',$entry->show->fresh()->analytics_sync_status);
        $this->assertNull($pay->payForReport($entry->fresh()));
        $this->assertEquals(1200,$entry->fresh()->currentReportSales());
        $this->assertEquals(0, (float) $entry->fresh()->gross_revenue);

        $this->importAnalytics($entry, ['estimated_earnings'=>'1000.00']);
        $fresh = $entry->fresh();
        $this->assertSame('complete',$fresh->show->analytics_sync_status);
        $this->assertSame('admin_approved',$fresh->status);
        $this->assertSame('approved',$fresh->approval_status);
        $this->assertEquals($locked,$fresh->locked_at);
        $this->assertEquals(200,(float)$fresh->product_cost);
        $this->assertEquals(0,(float)$fresh->gross_revenue);
        $this->assertEquals(80,$pay->payForReport($fresh)['amount']);
        $this->assertSame(0,Payout::count());

        Livewire::test(ListStreamerLogEntries::class)->set('activeTab','approved')->call('loadTable')
            ->assertSee('Late Analytics Fixture')->assertSee('Approved')
            ->assertSee('$1,200.00')->assertSee('Est. pay')->assertSee('$80.00');
    }

    public function test_delayed_api_and_settlement_import_refresh_existing_draft_lines_but_not_finalized_pay(): void
    {
        $entry = $this->pendingWhatnotReport();
        $run = \App\Models\WeeklyPayoutBatch::create([
            'week_start'=>now()->subDays(6)->toDateString(),'week_end'=>now()->toDateString(),'status'=>'draft',
        ]);
        $payout = Payout::create([
            'show_id'=>$entry->show_id,'streamer_id'=>$entry->streamer_id,'payout_type'=>'profit_share',
            'calculated_payout'=>0,'status'=>'draft','weekly_payout_batch_id'=>$run->id,'automatic_calculation'=>['source'=>'show_formula'],
        ]);
        $this->importAnalytics($entry,['sales'=>'1200.00']);
        $this->assertEquals(0,(float)$payout->fresh()->calculated_payout);
        $this->assertNull(app(PayoutService::class)->payForReport($entry->fresh()));
        $this->importAnalytics($entry,['estimated_earnings'=>'1000.00']);

        $this->assertEquals(80,(float)$payout->fresh()->calculated_payout);
        $this->assertEquals(80,(float)$run->fresh()->total_payout);
        $this->assertEquals(1200,(float)$payout->fresh()->gross_show_revenue);
        $this->assertEquals(80,app(PayoutService::class)->payForReport($entry->fresh())['amount']);
        $this->assertSame(1,Payout::count());
        // Repeated import does not add duplicate lines or change approval.
        $this->importAnalytics($entry,['sales'=>'1200.00','estimated_earnings'=>'1000.00']);
        $this->assertSame(1,Payout::count());

        // Seller Hub collector subsequently provides actual completed earnings.
        $show = $entry->show->fresh();
        $bundle = [
            'requested_channel_username'=>'late-earnings-fixture','verified_channel_username'=>'late-earnings-fixture',
            'shows'=>[[
                'whatnot_show_id'=>$show->whatnot_show_id,'title'=>$show->title,
                'show_date'=>$show->show_date->toDateString(),'completed_earnings'=>900,
            ]],
        ];
        app(\App\Services\WhatnotDesktopIngestor::class)->ingest($bundle);
        $this->assertEquals(70,(float)$payout->fresh()->calculated_payout);
        $this->assertEquals(70,(float)$run->fresh()->total_payout);

        Livewire::test(ListStreamerLogEntries::class)->set('activeTab','approved')->call('loadTable')
            ->assertSee('Late Analytics Fixture')->assertSee('Pay (draft)')->assertSee('$70.00');

        $payout->fresh()->update(['status'=>'approved']);
        $run->fresh()->update(['status'=>'finalized']);
        $bundle['shows'][0]['completed_earnings'] = 800;
        app(\App\Services\WhatnotDesktopIngestor::class)->ingest($bundle);
        $this->assertEquals(800,(float)$show->fresh()->completed_earnings);
        $this->assertEquals(70,(float)$payout->fresh()->calculated_payout);
        $this->assertEquals(70,(float)$run->fresh()->total_payout);
        $this->assertEquals(70,app(PayoutService::class)->payForReport($entry->fresh())['amount']);
        $this->assertSame('admin_approved',$entry->fresh()->status);
        $this->assertSame(1,Payout::count());
    }

    public function test_real_zero_earnings_arrives_after_gross_without_becoming_missing_pay(): void
    {
        $entry = $this->pendingWhatnotReport(0);
        $run = \App\Models\WeeklyPayoutBatch::create(['week_start'=>now()->subDays(6),'week_end'=>now(),'status'=>'draft']);
        $payout = Payout::create(['show_id'=>$entry->show_id,'streamer_id'=>$entry->streamer_id,'payout_type'=>'profit_share',
            'calculated_payout'=>0,'status'=>'draft','weekly_payout_batch_id'=>$run->id,'automatic_calculation'=>['source'=>'show_formula']]);
        $this->importAnalytics($entry,['sales'=>'0.00']);
        $this->assertNull(app(PayoutService::class)->payForReport($entry->fresh()));
        $this->assertEquals(0,$entry->fresh()->currentReportSales());

        $this->importAnalytics($entry,['estimated_earnings'=>'0.00']);
        $fresh = $entry->fresh();
        $this->assertEquals(0,\App\Support\ProfitShareFormula::earningsForShow($fresh->show));
        $this->assertEquals(0,app(PayoutService::class)->payForReport($fresh)['amount']);
        $this->assertSame('draft',app(PayoutService::class)->payForReport($fresh)['state']);
        $this->assertSame(1,Payout::count());
    }


    public function test_manual_report_sales_remains_as_filed(): void
    {
        $this->owner();
        $report = $this->report();
        $report->update(['gross_revenue'=>1111]);
        $this->assertEquals(1111,$report->fresh()->currentReportSales());
    }

    public function test_open_correction_draft_and_signed_posted_deductions_are_not_automatically_rewritten(): void
    {
        $entry = $this->pendingWhatnotReport();
        $run = \App\Models\WeeklyPayoutBatch::create(['week_start'=>now()->subDays(6),'week_end'=>now(),'status'=>'draft']);
        $payout = Payout::create([
            'show_id'=>$entry->show_id,'streamer_id'=>$entry->streamer_id,'payout_type'=>'profit_share',
            'calculated_payout'=>77,'loan_repayment_deducted'=>5,'ledger_charges_deducted'=>-2,
            'status'=>'draft','weekly_payout_batch_id'=>$run->id,
        ]);
        activity('pay_run')->performedOn($run)->withProperties([
            'pay_run_id'=>$run->id,'lines'=>$run->payouts()->get()->toArray(),
        ])->log('Pay run correction draft opened with preserved postings');
        $run->recalculateTotal();
        $this->importAnalytics($entry,['sales'=>'1200.00','estimated_earnings'=>'1000.00']);
        $this->assertEquals(1000,(float)$entry->show->fresh()->whatnot_net);
        $this->assertEquals(77,(float)$payout->fresh()->calculated_payout);
        $this->assertEquals(5,(float)$payout->fresh()->loan_repayment_deducted);
        $this->assertEquals(-2,(float)$payout->fresh()->ledger_charges_deducted);
        $this->assertEquals(77,(float)$run->fresh()->total_payout);
        $this->assertSame('admin_approved',$entry->fresh()->status);
        $this->assertSame(1,Payout::count());
    }


    public function test_draft_refresh_leaves_non_formula_payout_types_and_unassigned_lines_alone(): void
    {
        $entry = $this->pendingWhatnotReport();
        $run = \App\Models\WeeklyPayoutBatch::create(['week_start'=>now()->subDays(6),'week_end'=>now(),'status'=>'draft']);
        $main = Payout::create(['show_id'=>$entry->show_id,'streamer_id'=>$entry->streamer_id,'payout_type'=>'profit_share',
            'calculated_payout'=>0,'status'=>'draft','weekly_payout_batch_id'=>$run->id,'automatic_calculation'=>['source'=>'show_formula']]);
        $nonFormula = Payout::create(['show_id'=>$entry->show_id,'streamer_id'=>$entry->streamer_id,'payout_type'=>'fulfillment_shipments',
            'calculated_payout'=>15,'calculation_notes'=>'[OTHER_PAYMENT] +$5.00: unrelated fixture',
            'status'=>'draft','weekly_payout_batch_id'=>$run->id]);
        $unassigned = Payout::create(['show_id'=>$entry->show_id,'streamer_id'=>$entry->streamer_id,'payout_type'=>'show_tips',
            'calculated_payout'=>9,'status'=>'draft']);
        $run->recalculateTotal();

        $this->importAnalytics($entry,['sales'=>'1200.00','estimated_earnings'=>'1000.00']);
        $this->assertEquals(80,(float)$main->fresh()->calculated_payout);
        $this->assertEquals(15,(float)$nonFormula->fresh()->calculated_payout);
        $this->assertSame('[OTHER_PAYMENT] +$5.00: unrelated fixture',$nonFormula->fresh()->calculation_notes);
        $this->assertEquals(9,(float)$unassigned->fresh()->calculated_payout);
        $this->assertNull($unassigned->fresh()->weekly_payout_batch_id);
        $this->assertEquals(95,(float)$run->fresh()->total_payout);
        $this->assertSame(3,Payout::count());
    }


    public function test_shared_arrangement_draft_report_shows_provisional_pay_without_preparing_a_wage_run(): void
    {
        $entry = $this->pendingWhatnotReport(approve: false);
        $member = $entry->streamer;
        $business = \App\Models\Business::where('short_name','VCX')->firstOrFail();
        $member->forceFill(['business_id'=>$business->id,'member_type'=>'streamer','streamer_type'=>'in_house'])->save();
        \App\Support\PaymentStructure::saveOverrides($member, [
            'payout_type'=>'shift_share','hourly_rate'=>22,'pwe_rate'=>1,'label_rate'=>1.5,
            'payout_percentage'=>30,'burden_rate_type'=>'flat','burden_rate_value'=>50,'include_tips'=>false,
        ]);
        \App\Models\Setting::set(\App\Support\InventoryRepurchaseTransfer::IDS,json_encode([$member->id]));
        \App\Models\Setting::set('payroll_addback_streamer_'.$member->id,json_encode([
            'enabled'=>true,'weekly_effective_from'=>now()->subWeeks(2)->toDateString(),
            'amount'=>250,'monthly_cap'=>1000,'max_per_month'=>4,'payday_offset_days'=>2,
        ]));
        // A draft report still gets a preview with entered product cost.
        $this->importAnalytics($entry,['sales'=>'1200.00']);
        Livewire::test(ListStreamerLogEntries::class)->set('activeTab','all')->call('loadTable')
            ->assertSee('Late Analytics Fixture')->assertSee('Waiting for Whatnot financial data');
        $this->importAnalytics($entry,['estimated_earnings'=>'1000.00']);

        $preview = app(PayoutService::class)->payForReport($entry->fresh());
        $this->assertSame('estimate',$preview['state']);
        $this->assertTrue($preview['provisional']);
        $this->assertEquals(165,$preview['amount']);
        Livewire::test(ListStreamerLogEntries::class)->set('activeTab','all')->call('loadTable')
            ->assertSee('Late Analytics Fixture')->assertSee('Est. pay (provisional)')->assertSee('$165.00');
        $this->assertSame(0,Payout::count());
        $this->assertDatabaseCount('weekly_payout_batches',0);
        $this->assertDatabaseCount('shared_weekly_burdens',0);

        // Two genuinely conflicting wage types with no prior typed run
        // should explain ambiguity rather than inventing which one is due.
        $correctType = \App\Models\PayRunType::create(['name'=>'Conflicting one','kind'=>'wages','active'=>true,'frequency'=>'weekly','anchor'=>now()->subDay()->toDateString()]);
        \App\Models\PayRunType::create(['name'=>'Conflicting two','kind'=>'wages','active'=>true,'frequency'=>'weekly','anchor'=>now()->subDays(2)->toDateString()]);
        $this->assertNull(app(PayoutService::class)->payForReport($entry->fresh()));
        Livewire::test(ListStreamerLogEntries::class)->set('activeTab','all')->call('loadTable')
            ->assertSee('Shared weekly wage schedules differ; choose the wage period before estimating the burden.');
        $this->assertDatabaseCount('shared_weekly_burdens',0);
        $this->assertSame(0,Payout::count());

        // The business's own last wage run now establishes the correct
        // global type; an unrelated active schedule must not suppress pay.
        $date = $entry->show->show_date->copy();
        \App\Models\WeeklyPayoutBatch::create([
            'business_id'=>$business->id,'kind'=>'wages','pay_run_type_id'=>$correctType->id,
            'week_start'=>$date->copy()->subDays(7),'week_end'=>$date->copy()->subDay(),'status'=>'finalized',
        ]);
        $resolved = app(PayoutService::class)->payForReport($entry->fresh());
        $this->assertEquals(165,$resolved['amount']);
        $this->assertTrue($resolved['provisional']);
        $this->assertDatabaseCount('weekly_payout_batches',1);
        $this->assertDatabaseCount('shared_weekly_burdens',0);
        $this->assertSame(0,Payout::count());
    }


    public function test_late_analytics_and_hourly_sync_preserve_saved_manual_additions_overrides_and_removed_payments(): void
    {
        $entry = $this->pendingWhatnotReport();
        $run = \App\Models\WeeklyPayoutBatch::create(['week_start'=>now()->subDays(6),'week_end'=>now(),'status'=>'draft']);
        $main = Payout::create(['show_id'=>$entry->show_id,'streamer_id'=>$entry->streamer_id,'payout_type'=>'profit_share',
            'calculated_payout'=>0,'status'=>'draft','weekly_payout_batch_id'=>$run->id,'automatic_calculation'=>['source'=>'show_formula']]);
        $removed = Payout::create(['show_id'=>$entry->show_id,'streamer_id'=>$entry->streamer_id,'payout_type'=>'show_hours',
            'calculated_payout'=>20,'status'=>'draft','weekly_payout_batch_id'=>$run->id,'automatic_calculation'=>['source'=>'show_formula']]);
        $manual = Payout::create(['streamer_id'=>$entry->streamer_id,'payout_type'=>'run_adjustment',
            'calculated_payout'=>13,'calculation_notes'=>'Authorized addition','status'=>'draft','weekly_payout_batch_id'=>$run->id,
            'automatic_calculation'=>['source'=>'manual']]);
        $removed->removeFromDraft();
        $this->importAnalytics($entry,['sales'=>'1200.00','estimated_earnings'=>'1000.00']);
        $this->assertEquals(80,(float)$main->fresh()->calculated_payout);
        $this->assertEquals(93,(float)$run->fresh()->total_payout);
        $main->fresh()->update(['calculated_payout'=>61,'calculation_notes'=>'Admin agreed amount']);
        $this->assertTrue($main->fresh()->isManualPayrollAmount());
        $this->importAnalytics($entry,['estimated_earnings'=>'1100.00']);
        app(\App\Services\WhatnotDraftPayrollRefresh::class)->refreshOpenDrafts();
        $this->assertEquals(61,(float)$main->fresh()->calculated_payout);
        $this->assertEquals(13,(float)$manual->fresh()->calculated_payout);
        $this->assertEquals(74,(float)$run->fresh()->total_payout);
        $this->assertNull($removed->fresh());
        $this->assertCount(2,$run->fresh()->payouts);
        $this->assertContains("show:{$entry->show_id}:{$entry->streamer_id}:show_hours",$run->fresh()->payout_exclusions);
        $this->assertNotEmpty($run->fresh()->auto_refresh_review);
    }

    public function test_ambiguous_legacy_draft_amount_is_not_overwritten_by_import(): void
    {
        $entry = $this->pendingWhatnotReport();
        $run = \App\Models\WeeklyPayoutBatch::create(['week_start'=>now()->subDays(6),'week_end'=>now(),'status'=>'draft']);
        $line = Payout::create(['show_id'=>$entry->show_id,'streamer_id'=>$entry->streamer_id,'payout_type'=>'profit_share',
            'calculated_payout'=>42,'status'=>'draft','weekly_payout_batch_id'=>$run->id]);
        $this->importAnalytics($entry,['sales'=>'1200.00','estimated_earnings'=>'1000.00']);
        $this->assertEquals(42,(float)$line->fresh()->calculated_payout);
        $this->assertNotEmpty($run->fresh()->auto_refresh_review);
    }


    public function test_real_formula_created_line_refreshes_for_approved_report_cost_change_and_idempotent_retry(): void
    {
        $entry = $this->pendingWhatnotReport();
        $this->importAnalytics($entry,['sales'=>'1200.00','estimated_earnings'=>'1000.00']);
        $run = \App\Models\WeeklyPayoutBatch::create(['week_start'=>now()->subDays(6),'week_end'=>now(),'status'=>'draft']);
        $generated = app(PayoutService::class)->calculateForShow($entry->fresh()->show->load(['streamers','streamerLogEntry','channel']))[0];
        $this->assertTrue($generated->isAutomaticPayrollAmount('show_formula'));
        $generated->update(['weekly_payout_batch_id'=>$run->id]);
        $this->assertEquals(80,(float)$generated->fresh()->calculated_payout);
        $entry->fresh()->update(['product_cost'=>300]);
        app(\App\Services\WhatnotDraftPayrollRefresh::class)->refreshOpenDrafts();
        $this->assertEquals(70,(float)$generated->fresh()->calculated_payout);
        $this->assertEquals(70,(float)$run->fresh()->total_payout);
        $fingerprint = $generated->fresh()->automatic_calculation;
        app(\App\Services\WhatnotDraftPayrollRefresh::class)->refreshOpenDrafts();
        $this->assertSame($fingerprint,$generated->fresh()->automatic_calculation);
        $this->assertCount(1,$run->fresh()->payouts);
    }

}
