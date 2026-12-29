<?php

namespace Tests\Feature\Payouts;

use App\Filament\Resources\WeeklyPayoutBatchResource\Pages\CreateWeeklyPayoutBatch;
use App\Models\Business;
use App\Models\Payout;
use App\Models\PayRunType;
use App\Models\Setting;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use App\Services\PayRunAutomationService;
use App\Support\AdminModules;
use App\Support\PaymentStructure;
use App\Support\PayRunSchedules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Profit share on its own (monthly) runs while hourly pay and other wages
 * stay weekly; runs of any type for any dates; nothing changes until on.
 */
class PayRunSchedulesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $person;
    private Streamer $streamer;
    private WhatnotChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-15 18:00:00');
        Setting::set('hours_tracking_since', '2026-09-01');
        Setting::set('show_reports_required_from', '');
        Setting::set('enabled_admin_modules', json_encode(array_keys(AdminModules::definitions())));
        AdminModules::flushMemo();

        $this->owner = User::factory()->create(['email' => 'dbellcreations@gmail.com']);
        $this->actingAs($this->owner);
        $this->person = User::factory()->create();
        $this->channel = WhatnotChannel::create(['name' => 'Vortex Cards', 'status' => 'active']);

        $defaults = ['payout_type' => 'profit_share', 'payout_cadence' => 'weekly', 'payout_percentage' => 10, 'include_tips' => false, 'hourly_rate' => 15];
        PaymentStructure::saveDefaults('streamer', $defaults);
        foreach (Business::all() as $b) {
            PaymentStructure::saveDefaults('streamer', $defaults, $b->id);
        }
        $this->streamer = Streamer::create([
            'name' => 'Sam', 'user_id' => $this->person->id, 'member_type' => 'streamer',
            'streamer_type' => 'in_house', 'status' => 'active', 'compensation_override_fields' => [],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function show(string $date): Show
    {
        $show = Show::create([
            'whatnot_channel_id' => $this->channel->id, 'title' => 'Show '.$date, 'show_date' => $date,
            'gross_revenue' => 1000, 'whatnot_net' => 900, 'tips' => 0, 'units_sold' => 10,
            'status' => 'reconciled', 'is_operational' => true, 'created_by' => $this->owner->id,
        ]);
        $show->streamers()->attach($this->streamer->id, ['is_primary' => true]);
        StreamerLogEntry::create([
            'show_id' => $show->id, 'streamer_id' => $this->streamer->id, 'status' => 'admin_approved', 'approval_status' => 'approved',
            'submitted_at' => now(), 'reviewed_at' => now(), 'hours_streamed' => 2, 'hours_review' => 'report', 'product_cost' => 0,
        ]);

        return $show;
    }

    public function test_manual_is_default_even_when_the_old_global_switch_is_on(): void
    {
        Setting::set('payroll_auto_setup_enabled', '1');
        $this->show('2026-10-14');
        $this->artisan('payroll:sync-pay-runs')->assertSuccessful();
        $this->artisan('payroll:sync-pay-runs', ['--force' => true])->assertSuccessful();
        $this->assertSame(0, WeeklyPayoutBatch::count());
        $this->assertSame(0, PayRunType::where('auto_create', true)->count());
    }

    public function test_only_explicitly_opted_in_types_create_runs(): void
    {
        $wages = PayRunType::where('name', 'Wages')->sole();
        $wages->update(['schedule_enabled' => true, 'auto_create' => true]);
        $this->show('2026-10-14');
        $service = app(PayRunAutomationService::class);
        $first = $service->syncAllForWeek('2026-10-14', true, scheduled: true);
        $second = $service->syncAllForWeek('2026-10-14', true, scheduled: true);
        $run = WeeklyPayoutBatch::sole();
        $this->assertSame($wages->id, $run->pay_run_type_id);
        $this->assertSame('wages', $run->kind);
        $this->assertSame(['show_hours'], $run->payouts()->pluck('payout_type')->all());
        $this->assertEquals(30, (float) $run->total_payout);
    }

    public function test_combined_run_keeps_wages_and_share_as_separate_lines(): void
    {
        $show = $this->show('2026-10-14');
        Livewire::test(CreateWeeklyPayoutBatch::class)
            ->fillForm(['kind' => '', 'week_start' => '2026-10-10', 'week_end' => '2026-10-20'])
            ->call('create')->assertHasNoFormErrors();
        $run = WeeklyPayoutBatch::sole();
        $this->assertNull($run->kind);
        $this->assertEqualsCanonicalizing(['profit_share', 'show_hours'], $run->payouts()->pluck('payout_type')->all());
        $this->assertSame('2026-10-20', $run->week_end->toDateString());
    }

    public function test_named_type_snapshots_coverage_and_name_when_created(): void
    {
        $type = PayRunType::create(['name' => 'October commissions', 'kind' => 'share']);
        $this->show('2026-10-14');
        Livewire::test(CreateWeeklyPayoutBatch::class)
            ->fillForm(['pay_run_type_id' => $type->id, 'week_start' => '2026-10-01', 'week_end' => '2026-10-20'])
            ->call('create')->assertHasNoFormErrors();
        $run = WeeklyPayoutBatch::sole();
        $type->update(['name' => 'Renamed', 'kind' => 'wages']);
        $this->assertSame('share', $run->fresh()->kind);
        $this->assertSame('October commissions', $run->kindLabel());
        $this->assertSame(['profit_share'], $run->payouts()->pluck('payout_type')->all());
    }

    public function test_finalized_pay_is_not_recalculated_by_another_run(): void
    {
        $show = $this->show('2026-10-14');
        $service = app(PayRunAutomationService::class);
        $run = $service->syncWeek('2026-10-14', true, null, 'share')['batch'];
        $run->update(['status' => 'finalized']);
        $line = $run->payouts()->sole();
        $before = $line->getAttributes();
        $show->update(['whatnot_net' => 5000]);
        $service->syncWeek('2026-10-14', true, null, 'wages');
        $this->assertSame($before, $line->fresh()->getAttributes());
    }

    public function test_an_admin_creates_a_run_of_any_type_for_custom_dates(): void
    {
        $this->show('2026-10-03');
        $this->show('2026-10-14');

        Livewire::test(CreateWeeklyPayoutBatch::class)
            ->fillForm(['kind' => 'share', 'dates_mode' => 'custom', 'week_start' => '2026-10-01', 'week_end' => '2026-10-10'])
            ->call('create')
            ->assertHasNoFormErrors();

        $run = WeeklyPayoutBatch::where('kind', 'share')->sole();
        $this->assertSame('2026-10-10', $run->week_end->toDateString());
        $this->assertSame(1, $run->payouts()->count(), 'only the show inside the custom dates');

        // The same type cannot overlap; another type can.
        $this->expectException(\RuntimeException::class);
        WeeklyPayoutBatch::create(['kind' => 'share', 'week_start' => '2026-10-05', 'week_end' => '2026-10-20', 'status' => 'draft']);
    }

    public function test_a_wages_run_may_overlap_a_share_run(): void
    {
        WeeklyPayoutBatch::create(['kind' => 'share', 'week_start' => '2026-10-01', 'week_end' => '2026-10-31', 'status' => 'draft']);
        $wages = WeeklyPayoutBatch::create(['kind' => 'wages', 'week_start' => '2026-10-12', 'week_end' => '2026-10-18', 'status' => 'draft']);

        $this->assertTrue($wages->exists);
    }

    public function test_admin_can_save_a_manual_type_and_disable_its_automation(): void
    {
        $new = PayRunType::count();
        Livewire::test(\App\Filament\Pages\PaymentStructures::class)
            ->call('addRunType')
            ->set("run_types.$new.name", 'Bonus wages')
            ->set("run_types.$new.auto_create", true)
            ->call('save')->assertHasNoErrors();
        $type = PayRunType::where('name', 'Bonus wages')->sole();
        $this->assertFalse($type->schedule_enabled);
        $this->assertFalse($type->auto_create, 'Automatic creation requires a schedule');
        $this->assertSame('wages', $type->kind);
    }

    public function test_schedule_suggests_dates_but_custom_dates_still_work(): void
    {
        $type = PayRunType::where('name', 'Profit share')->sole();
        $type->update(['schedule_enabled' => true]);
        Livewire::test(CreateWeeklyPayoutBatch::class)
            ->fillForm(['pay_run_type_id' => $type->id, 'dates_mode' => 'schedule', 'week_start' => '2026-09-14'])
            ->call('create')->assertHasNoFormErrors();
        $run = WeeklyPayoutBatch::sole();
        $this->assertSame(['2026-09-01', '2026-09-30'], [$run->week_start->toDateString(), $run->week_end->toDateString()]);
        Livewire::test(CreateWeeklyPayoutBatch::class)
            ->fillForm(['pay_run_type_id' => $type->id, 'week_start' => '2026-10-02', 'week_end' => '2026-10-09'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame('2026-10-09', WeeklyPayoutBatch::orderByDesc('id')->first()->week_end->toDateString());
        $this->assertFalse($type->auto_create);
    }

    public function test_schedule_periods(): void
    {
        $this->assertSame(['2026-10-15', '2026-11-14'], $this->period('share', '2026-10-20', ['frequency' => 'monthly', 'anchor' => '2026-01-15']));
        $this->assertSame(['2026-09-15', '2026-10-14'], $this->period('share', '2026-10-02', ['frequency' => 'monthly', 'anchor' => '2026-01-15']));
        $this->assertSame(['2026-10-16', '2026-10-31'], $this->period('share', '2026-10-20', ['frequency' => 'semimonthly']));
        $a = $this->period('wages', '2026-10-13', ['frequency' => 'biweekly', 'anchor' => '2026-10-05']);
        $b = $this->period('wages', '2026-10-17', ['frequency' => 'biweekly', 'anchor' => '2026-10-05']);
        $this->assertSame(['2026-10-05', '2026-10-18'], $a);
        $this->assertSame($a, $b);
    }

    private function period(string $kind, string $date, array $cfg): array
    {
        return array_map(fn ($d) => $d->toDateString(), PayRunSchedules::standardPeriod($kind, $date, $cfg));
    }
    public function test_new_run_form_can_save_and_select_a_new_reusable_type(): void
    {
        Livewire::test(CreateWeeklyPayoutBatch::class)
            ->callFormComponentAction('pay_run_type_id', 'createOption', data: ['name' => 'Friday commissions', 'kind' => 'share'])
            ->assertHasNoFormErrors()
            ->fillForm(['week_start' => '2026-10-01', 'week_end' => '2026-10-08'])
            ->call('create')->assertHasNoFormErrors();
        $type = PayRunType::where('name', 'Friday commissions')->sole();
        $run = WeeklyPayoutBatch::sole();
        $this->assertSame($type->id, $run->pay_run_type_id);
        $this->assertSame('share', $run->kind);
        $this->assertFalse($type->auto_create);
        $this->assertFalse($type->schedule_enabled);
    }

    public function test_deleting_a_custom_type_preserves_existing_run_history(): void
    {
        $type = PayRunType::create(['name' => 'Custom monthly share', 'kind' => 'share']);
        $run = WeeklyPayoutBatch::create(['pay_run_type_id' => $type->id, 'pay_run_type_name' => $type->name,
            'kind' => 'share', 'week_start' => '2026-10-01', 'week_end' => '2026-10-31', 'status' => 'draft']);
        $page = Livewire::test(\App\Filament\Pages\PaymentStructures::class);
        $index = collect($page->get('run_types'))->search(fn ($row) => $row['id'] === $type->id);
        $page->call('deleteRunType', $index);
        $this->assertDatabaseMissing('pay_run_types', ['id' => $type->id]);
        $run->refresh();
        $this->assertNull($run->pay_run_type_id);
        $this->assertSame('Custom monthly share', $run->kindLabel());
        $this->assertSame('share', $run->kind);
        $this->assertSame('2026-10-31', $run->week_end->toDateString());
    }


    public function test_scheduled_partial_overlap_reports_conflict_and_continues_other_businesses_and_kinds(): void
    {
        $vcx = Business::where('short_name','VCX')->sole();
        $estill = Business::where('short_name','Estill')->sole();
        $this->streamer->update(['business_id'=>$vcx->id]);
        Streamer::create(['name'=>'Estill scheduler member','status'=>'active','business_id'=>$estill->id,'member_type'=>'streamer']);
        $wages = PayRunType::where('name','Wages')->sole();
        $wages->update(['schedule_enabled'=>true,'auto_create'=>true,'frequency'=>'weekly','anchor'=>'2026-10-12']);
        $share = PayRunType::where('name','Profit share')->sole();
        $share->update(['schedule_enabled'=>true,'auto_create'=>true,'frequency'=>'monthly','anchor'=>'2026-10-01']);
        $show = $this->show('2026-10-14');
        $manual = WeeklyPayoutBatch::create(['business_id'=>$vcx->id,'kind'=>'wages',
            'week_start'=>'2026-10-13','week_end'=>'2026-10-16','status'=>'draft','notes'=>'Manual special dates']);
        $line = Payout::create(['show_id'=>$show->id,'streamer_id'=>$this->streamer->id,'weekly_payout_batch_id'=>$manual->id,
            'payout_type'=>'show_hours','status'=>'draft','calculated_payout'=>64,'calculation_notes'=>'Manually reviewed wage line']);
        $manual->recalculateTotal();
        $beforeRun = $manual->fresh()->getAttributes();
        $beforeLine = $line->fresh()->getAttributes();
        Setting::set('payroll_last_automation_error','Cannot create this Pay Run because it overlaps Pay Run #86.');

        // This is the actual hourly scheduler command, not a simulated service call.
        $this->artisan('payroll:sync-pay-runs',['--week'=>'2026-10-15','--force'=>true])
            ->expectsOutputToContain("blocked by overlapping Pay Run #{$manual->id}")
            ->assertSuccessful();
        $this->assertSame($beforeRun,$manual->fresh()->getAttributes());
        $this->assertSame($beforeLine,$line->fresh()->getAttributes(),'A continuing share schedule cannot modify the blocked manual wage line');
        $this->assertDatabaseHas('weekly_payout_batches',['business_id'=>$vcx->id,'kind'=>'share','pay_run_type_id'=>$share->id]);
        $this->assertDatabaseHas('weekly_payout_batches',['business_id'=>$estill->id,'kind'=>'wages','pay_run_type_id'=>$wages->id]);
        $this->assertDatabaseHas('weekly_payout_batches',['business_id'=>$estill->id,'kind'=>'share','pay_run_type_id'=>$share->id]);
        $this->assertSame(4,WeeklyPayoutBatch::count());
        $this->assertSame('',Setting::get('payroll_last_automation_error'));
        $this->assertStringContainsString("Pay Run #{$manual->id}",Setting::get('payroll_last_automation_warning'));
        $this->assertStringContainsString('2026-10-12 – 2026-10-18',Setting::get('payroll_last_automation_warning'));
        $this->assertNotEmpty(Setting::get('payroll_last_automation_checked_at'));
        Livewire::test(\App\Filament\Pages\PaymentStructures::class)
            ->assertSee('Scheduled pay run notices')->assertSee("Pay Run #{$manual->id}");

        $this->artisan('payroll:sync-pay-runs',['--week'=>'2026-10-15','--force'=>true])
            ->expectsOutputToContain("blocked by overlapping Pay Run #{$manual->id}")->assertSuccessful();
        $this->assertSame(4,WeeklyPayoutBatch::count());
        $this->assertSame($beforeRun,$manual->fresh()->getAttributes());
        $this->assertSame($beforeLine,$line->fresh()->getAttributes());

        // The next non-overlapping weekly range proceeds and clears the old notice.
        $this->artisan('payroll:sync-pay-runs',['--week'=>'2026-10-22','--force'=>true])->assertSuccessful();
        $this->assertTrue(WeeklyPayoutBatch::where('business_id',$vcx->id)->where('kind','wages')->where('pay_run_type_id',$wages->id)->whereDate('week_start','2026-10-19')->exists());
        $this->assertSame('',Setting::get('payroll_last_automation_warning'));
        // A separate draft-refresh sweep may report a stale legacy amount
        // now that this run is no longer in conflict. It may never change
        // the saved run dates, amounts, payment set, or the manual line.
        $afterRun = $manual->fresh()->getAttributes();
        $this->assertNotEmpty($manual->fresh()->auto_refresh_review);
        unset($beforeRun['auto_refresh_review'], $afterRun['auto_refresh_review'], $beforeRun['updated_at'], $afterRun['updated_at']);
        $this->assertSame($beforeRun,$afterRun);
        $this->assertSame($beforeLine,$line->fresh()->getAttributes());
    }

    public function test_scheduled_covering_manual_draft_is_left_unchanged(): void
    {
        $wages = PayRunType::where('name','Wages')->sole();
        $wages->update(['schedule_enabled'=>true,'auto_create'=>true,'frequency'=>'weekly','anchor'=>'2026-10-12']);
        $show = $this->show('2026-10-14');
        $manual = WeeklyPayoutBatch::create(['kind'=>'wages','week_start'=>'2026-10-10','week_end'=>'2026-10-20','status'=>'draft']);
        $line = Payout::create(['show_id'=>$show->id,'streamer_id'=>$this->streamer->id,'weekly_payout_batch_id'=>$manual->id,
            'payout_type'=>'show_hours','status'=>'draft','calculated_payout'=>55]);
        $manual->recalculateTotal();
        $before = $manual->fresh()->getAttributes();
        $beforeLine = $line->fresh()->getAttributes();
        foreach ([1,2] as $_) $this->artisan('payroll:sync-pay-runs',['--week'=>'2026-10-15','--force'=>true])
            ->expectsOutputToContain("already covered by Pay Run #{$manual->id}")->assertSuccessful();
        $this->assertSame(1,WeeklyPayoutBatch::count());
        $this->assertSame(1,Payout::count());
        $this->assertSame($before,$manual->fresh()->getAttributes());
        $this->assertSame($beforeLine,$line->fresh()->getAttributes());
        $this->assertSame('',Setting::get('payroll_last_automation_error'));
    }

    public function test_exact_opted_in_closed_run_is_not_recalculated(): void
    {
        $wages = PayRunType::where('name','Wages')->sole();
        $wages->update(['schedule_enabled'=>true,'auto_create'=>true,'frequency'=>'weekly','anchor'=>'2026-10-12']);
        $show = $this->show('2026-10-14');
        $run = WeeklyPayoutBatch::create(['kind'=>'wages','pay_run_type_id'=>$wages->id,'pay_run_type_name'=>$wages->name,
            'week_start'=>'2026-10-12','week_end'=>'2026-10-18','status'=>'finalized','total_payout'=>23]);
        $line = Payout::create(['show_id'=>$show->id,'streamer_id'=>$this->streamer->id,'weekly_payout_batch_id'=>$run->id,
            'payout_type'=>'show_hours','status'=>'approved','calculated_payout'=>23]);
        $before = $run->fresh()->getAttributes();
        $beforeLine = $line->fresh()->getAttributes();
        $this->artisan('payroll:sync-pay-runs',['--week'=>'2026-10-15','--force'=>true])
            ->expectsOutputToContain("Unchanged Pay Run #{$run->id}")->assertSuccessful();
        $this->assertSame(1,WeeklyPayoutBatch::count());
        $this->assertSame($before,$run->fresh()->getAttributes());
        $this->assertSame($beforeLine,$line->fresh()->getAttributes());
    }

    public function test_legacy_all_business_covering_draft_is_never_split_by_the_scheduler(): void
    {
        $vcx = Business::where('short_name','VCX')->sole();
        $estill = Business::where('short_name','Estill')->sole();
        $this->streamer->update(['business_id'=>$vcx->id]);
        Streamer::create(['name'=>'Estill scheduler member','status'=>'active','business_id'=>$estill->id,'member_type'=>'streamer']);
        PayRunType::create(['name'=>'Scheduled combined','kind'=>null,'active'=>true,'schedule_enabled'=>true,
            'auto_create'=>true,'frequency'=>'weekly','anchor'=>'2026-10-12']);
        $show = $this->show('2026-10-14');
        $legacy = WeeklyPayoutBatch::create(['business_id'=>null,'kind'=>null,'week_start'=>'2026-10-12','week_end'=>'2026-10-18','status'=>'draft']);
        $line = Payout::create(['show_id'=>$show->id,'streamer_id'=>$this->streamer->id,'weekly_payout_batch_id'=>$legacy->id,
            'payout_type'=>'profit_share','status'=>'draft','calculated_payout'=>57]);
        $legacy->recalculateTotal();
        $before = $legacy->fresh()->getAttributes();
        $beforeLine = $line->fresh()->getAttributes();

        $this->artisan('payroll:sync-pay-runs',['--week'=>'2026-10-15','--force'=>true])
            ->expectsOutputToContain("already covered by Pay Run #{$legacy->id}")->assertSuccessful();
        $this->assertSame(1,WeeklyPayoutBatch::count());
        $this->assertSame(1,Payout::count());
        $this->assertSame($before,$legacy->fresh()->getAttributes());
        $this->assertSame($beforeLine,$line->fresh()->getAttributes());
        $notice = Setting::get('payroll_last_automation_warning');
        $this->assertStringContainsString($vcx->name,$notice);
        $this->assertStringContainsString($estill->name,$notice);
    }

    public function test_different_named_type_and_combined_conflicts_do_not_retag_existing_runs(): void
    {
        $wages = PayRunType::where('name','Wages')->sole();
        $wages->update(['schedule_enabled'=>true,'auto_create'=>true,'frequency'=>'weekly','anchor'=>'2026-10-12']);
        $other = PayRunType::create(['name'=>'Special manually named wages','kind'=>'wages']);
        $combined = PayRunType::create(['name'=>'Scheduled combined','kind'=>null,'active'=>true,'schedule_enabled'=>true,
            'auto_create'=>true,'frequency'=>'weekly','anchor'=>'2026-10-12']);
        $tips = PayRunType::create(['name'=>'Scheduled tips fixture','kind'=>'tips','active'=>true,'schedule_enabled'=>true,'auto_create'=>true,'frequency'=>'monthly','anchor'=>'2026-10-01']);
        $manual = WeeklyPayoutBatch::create(['kind'=>'wages','pay_run_type_id'=>$other->id,'pay_run_type_name'=>$other->name,
            'week_start'=>'2026-10-12','week_end'=>'2026-10-18','status'=>'draft']);
        $before = $manual->fresh()->getAttributes();

        $this->artisan('payroll:sync-pay-runs',['--week'=>'2026-10-15'])->assertSuccessful();
        $this->assertSame($before,$manual->fresh()->getAttributes());
        $this->assertSame(2,WeeklyPayoutBatch::count());
        $this->assertDatabaseHas('weekly_payout_batches',['kind'=>'tips','pay_run_type_id'=>$tips->id]);
        $this->assertDatabaseMissing('weekly_payout_batches',['pay_run_type_id'=>$wages->id]);
        $this->assertDatabaseMissing('weekly_payout_batches',['pay_run_type_id'=>$combined->id]);
        $notice = Setting::get('payroll_last_automation_warning');
        $this->assertStringContainsString('Scheduled Wages',$notice);
        $this->assertStringContainsString('Scheduled Scheduled combined',$notice);
        $this->assertStringContainsString("Pay Run #{$manual->id}",$notice);
    }

    public function test_manual_sync_keeps_overlap_guard_and_unexpected_scheduled_failure_is_not_masked(): void
    {
        $wages = PayRunType::where('name','Wages')->sole();
        $wages->update(['schedule_enabled'=>true,'auto_create'=>true,'frequency'=>'weekly','anchor'=>'2026-10-12']);
        $manual = WeeklyPayoutBatch::create(['kind'=>'wages','week_start'=>'2026-10-13','week_end'=>'2026-10-16','status'=>'draft']);
        try {
            app(PayRunAutomationService::class)->syncWeek('2026-10-15',true,null,'wages',$wages);
            $this->fail('The manual overlap guard must still throw.');
        } catch (\App\Exceptions\PayRunOverlap $e) {
            $this->assertSame($manual->id,$e->conflict->id);
        }
        $this->assertSame(1,WeeklyPayoutBatch::count());

        // Unrelated genuine payroll configuration failure still exits nonzero.
        $vcx = Business::where('short_name','VCX')->sole();
        $this->streamer->update(['business_id'=>$vcx->id]);
        Setting::set(\App\Support\InventoryRepurchaseTransfer::IDS,json_encode([$this->streamer->id,999999]));
        Setting::set('payroll_addback_streamer_'.$this->streamer->id,json_encode([
            'enabled'=>true,'weekly_effective_from'=>'2026-10-01','amount'=>250,
            'monthly_cap'=>1000,'max_per_month'=>4,'payday_offset_days'=>2,
        ]));
        \Illuminate\Support\Facades\Exceptions::fake();
        $this->artisan('payroll:sync-pay-runs',['--week'=>'2026-10-22','--force'=>true])
            ->expectsOutputToContain('Shared burden members must belong to one payroll business')->assertFailed();
        $this->assertStringContainsString('Shared burden members must belong to one payroll business',Setting::get('payroll_last_automation_error'));
        $this->assertSame(1,WeeklyPayoutBatch::count(),'The failing new run is rolled back');
    }


    public function test_exact_opted_in_correction_draft_with_posted_signed_deductions_is_not_rewritten(): void
    {
        $wages = PayRunType::where('name','Wages')->sole();
        $wages->update(['schedule_enabled'=>true,'auto_create'=>true,'frequency'=>'weekly','anchor'=>'2026-10-12']);
        $show = $this->show('2026-10-14');
        $run = WeeklyPayoutBatch::create(['kind'=>'wages','pay_run_type_id'=>$wages->id,'pay_run_type_name'=>$wages->name,
            'week_start'=>'2026-10-12','week_end'=>'2026-10-18','status'=>'draft']);
        $line = Payout::create(['show_id'=>$show->id,'streamer_id'=>$this->streamer->id,'weekly_payout_batch_id'=>$run->id,
            'payout_type'=>'show_hours','status'=>'draft','calculated_payout'=>26,'loan_repayment_deducted'=>5,'ledger_charges_deducted'=>-1]);
        $run->recalculateTotal();
        activity('pay_run')->performedOn($run)->withProperties(['pay_run_id'=>$run->id,'lines'=>$run->payouts()->get()->toArray()])
            ->log('Pay run correction draft opened with preserved postings');
        $before = $run->fresh()->getAttributes();
        $beforeLine = $line->fresh()->getAttributes();

        $this->artisan('payroll:sync-pay-runs',['--week'=>'2026-10-15','--force'=>true])
            ->expectsOutputToContain("Pay Run #{$run->id} contains preserved payroll postings")->assertSuccessful();
        $this->assertSame($before,$run->fresh()->getAttributes());
        $this->assertSame($beforeLine,$line->fresh()->getAttributes());
        $this->assertSame(1,WeeklyPayoutBatch::count());
    }

}
