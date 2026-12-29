<?php

namespace Tests\Feature\Payroll;

use App\Filament\Pages\UnchargedLedgers;
use App\Filament\Resources\WeeklyPayoutBatchResource\Pages\ViewWeeklyPayoutBatch;
use App\Livewire\LedgerCharges;
use App\Models\Business;
use App\Models\PayRunLedgerCharge;
use App\Models\Payout;
use App\Models\Setting;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use App\Services\LedgerChargeReport;
use App\Services\PayoutService;
use App\Services\PayRunLedgerChargeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Estill streamers' approved ledger chargebacks flow into their draft pay
 * run, can be edited or removed there, never take pay below zero (the rest
 * moves to the next run), and are withheld at finalization.
 */
class LedgerChargebacksInPayRunTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Business $estill;
    private Business $vcx;
    private WhatnotChannel $channel;
    private PayRunLedgerChargeService $charges;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email' => 'dbellcreations@gmail.com']);
        $this->actingAs($this->owner);
        Setting::set('enabled_admin_modules', json_encode(['streams', 'payouts', 'reporting']));
        \App\Support\AdminModules::flushMemo();
        $this->estill = Business::where('short_name', 'Estill')->firstOrFail();
        $this->vcx = Business::where('short_name', 'VCX')->firstOrFail();
        $this->channel = WhatnotChannel::create(['name' => 'VortexBreaks', 'status' => 'active']);
        $this->charges = app(PayRunLedgerChargeService::class);
    }

    private function member(string $name, Business $business): Streamer
    {
        return Streamer::create(['name' => $name, 'member_type' => 'streamer', 'streamer_type' => 'in_house', 'status' => 'active',
            'business_id' => $business->id, 'compensation_override_fields' => [], 'payout_type' => 'shift_share', 'payout_percentage' => 10]);
    }

    private function runWithPay(Streamer $streamer, float $pay): WeeklyPayoutBatch
    {
        $run = WeeklyPayoutBatch::create(['business_id' => $streamer->business_id, 'week_start' => now()->subDays(6)->toDateString(),
            'week_end' => now()->toDateString(), 'status' => 'draft']);
        Payout::create(['streamer_id' => $streamer->id, 'weekly_payout_batch_id' => $run->id, 'payout_type' => 'shift_share',
            'calculated_payout' => $pay, 'gross_show_revenue' => 0, 'owner_fee_deducted' => 0, 'tips_included' => 0, 'status' => 'draft']);

        return $run;
    }

    private function ledger(float $amount, ?Streamer $streamer, string $category = 'shipping', string $status = 'approved', ?string $when = null, ?Show $show = null): int
    {
        $id = DB::table('whatnot_ledger_entries')->insertGetId(['whatnot_channel_id' => $this->channel->id, 'created_date' => $when ?? now()->subHour(),
            'amount' => $amount, 'transaction_type' => 'Shipping charge', 'whatnot_order_id' => '555'.random_int(1000, 9999), 'message' => 'Label',
            'status' => 'Completed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ledger_attributions')->insert(['whatnot_ledger_entry_id' => $id, 'category' => $category, 'target' => $show ? 'show' : 'streamer',
            'show_id' => $show?->id, 'streamer_id' => $streamer?->id, 'business_id' => $streamer?->business_id, 'status' => $status,
            'reason' => 'test', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_approved_charges_flow_into_the_draft_and_come_off_net_pay(): void
    {
        $ed = $this->member('Estill Ed', $this->estill);
        $run = $this->runWithPay($ed, 100);
        $this->ledger(-12.50, $ed);
        $this->ledger(-7.50, $ed, 'refunds');
        $this->ledger(-99, $ed, 'shipping', 'pending');       // not approved: stays out
        $this->ledger(-5, $ed, 'shipping', 'approved', now()->subMonths(3)->toDateTimeString()); // outside this run's pay period

        $this->charges->sync($run);

        $this->assertSame(2, PayRunLedgerCharge::where('weekly_payout_batch_id', $run->id)->count());
        $preview = app(PayoutService::class)->previewFinalization($run);
        $this->assertEqualsWithDelta(20, $preview['ledger'], 0.001);
        $this->assertEqualsWithDelta(80, $preview['net'], 0.001);

        // The by-streamer popup lists both, with what will happen to each.
        $page = Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->getRouteKey()])
            ->assertSee('View by streamer')
            ->mountAction('runChargebacks', ['streamer' => 'Estill Ed'])->assertHasNoErrors();
        $modal = implode('', $page->effects['partials'] ?? []);
        $this->assertStringContainsString('Everyone', $modal);
        $this->assertStringContainsString('Estill Ed', $modal);
        $this->assertStringContainsString('Will deduct', $modal);

        // ...and a charge can be removed right from that list, which stays open.
        $first = PayRunLedgerCharge::where('weekly_payout_batch_id', $run->id)->orderBy('id')->first();
        $page->mountAction('removeLedgerCharge', ['charge_id' => $first->id])
            ->set('mountedActions.1.data.reason', 'Waived from the list')->callMountedAction()->assertHasNoErrors();
        $this->assertSame('removed', $first->fresh()->status);
        $this->assertSame('runChargebacks', $page->get('mountedActions')[0]['name'] ?? null);
        $first->update(['status' => 'pending', 'edited' => false, 'reason' => null]);

        // A second sync adds nothing twice.
        $this->charges->sync($run);
        $this->assertSame(2, PayRunLedgerCharge::where('weekly_payout_batch_id', $run->id)->count());
    }

    public function test_a_draft_for_an_old_week_picks_up_that_weeks_charges(): void
    {
        $ed = $this->member('Estill Ed', $this->estill);
        $old = $this->ledger(-5, $ed, 'shipping', 'approved', now()->subMonths(3)->toDateTimeString());
        $this->ledger(-12.50, $ed); // this week: not in the old run

        $run = WeeklyPayoutBatch::create(['business_id' => $ed->business_id, 'week_start' => now()->subMonths(3)->subDays(3)->toDateString(),
            'week_end' => now()->subMonths(3)->addDays(3)->toDateString(), 'status' => 'draft']);
        Payout::create(['streamer_id' => $ed->id, 'weekly_payout_batch_id' => $run->id, 'payout_type' => 'shift_share',
            'calculated_payout' => 50, 'gross_show_revenue' => 0, 'owner_fee_deducted' => 0, 'tips_included' => 0, 'status' => 'draft']);

        $this->charges->sync($run);

        $this->assertSame([$old], PayRunLedgerCharge::where('weekly_payout_batch_id', $run->id)->pluck('whatnot_ledger_entry_id')->all());
    }

    public function test_a_pay_run_type_decides_whether_its_runs_take_chargebacks(): void
    {
        $ed = $this->member('Estill Ed', $this->estill);
        $type = \App\Models\PayRunType::create(['name' => 'Estill weekly', 'kind' => 'share', 'active' => true, 'ledger_charges' => false]);
        $run = $this->runWithPay($ed, 100);
        $run->update(['pay_run_type_id' => $type->id]);
        $this->ledger(-10, $ed);

        $this->charges->sync($run);
        $this->assertSame(0, PayRunLedgerCharge::count());

        $type->update(['ledger_charges' => true]);
        $this->charges->sync($run->fresh());
        $this->assertSame(1, PayRunLedgerCharge::count());

        // The switch lives on Payment Structures with the other type settings.
        \Livewire\Livewire::test(\App\Filament\Pages\PaymentStructures::class)
            ->assertSee('Take ledger chargebacks')
            ->assertSet('run_types.0.ledger_charges', true)
            ->assertDontSee('Ledger chargebacks start date');
    }

    public function test_vcx_draft_pair_expected_pay_uses_actual_posting_order_and_matches_finalized_lines(): void
    {
        $member = $this->member('VCX personal corrections', $this->vcx);
        $member->forceFill(['ledger_charge_policy' => 'deduct'])->save();
        $other = WhatnotChannel::create(['name' => 'Vortex Collects fixture', 'status' => 'active']);
        $cards = WhatnotChannel::create(['name' => 'Vortex Cards', 'status' => 'active']);
        $run = $this->runWithPay($member, 8);
        $run->payouts()->firstOrFail()->forceFill(['whatnot_channel_id' => $other->id])->save();
        foreach ([[$this->channel->id, 50, 10], [$cards->id, 10, 3]] as [$channel, $pay, $tips]) {
            (new Payout)->forceFill([
                'weekly_payout_batch_id' => $run->id, 'streamer_id' => $member->id,
                'whatnot_channel_id' => $channel, 'payout_type' => 'hourly',
                'calculated_payout' => $pay, 'tips_included' => $tips, 'status' => 'draft',
            ])->save();
        }
        $loan = \App\Models\StreamerLoan::create([
            'streamer_id' => $member->id, 'label' => 'Fixture advance', 'original_amount' => 100,
            'remaining_balance' => 100, 'weekly_repayment' => 3, 'deduct_from_payout' => true, 'status' => 'active',
        ]);
        $this->ledger(-20, $member, 'shipping');
        $credit = $this->ledger(5, $member, 'correction');
        $carried = $this->ledger(-100, $member, 'refunds');
        $run->recalculateTotal();
        $this->charges->sync($run);

        $service = app(\App\Services\VcxPayRunReconciliation::class);
        $draft = $service->forRun($run);
        $this->assertEquals(60, $draft['groups']['Breaks + Cards']['recorded']);
        $pair = $draft['projection']['groups']['Breaks + Cards'];
        $this->assertEquals(50, $pair['recorded']); // $15 net ledger: first $5 on other channel, next $10 on Breaks.
        $this->assertEquals(13, $pair['tips']);
        $this->assertEquals(10, $pair['ledger']);
        $this->assertEquals(0, $pair['loans']); // the $3 loan is posted on other channel
        $this->assertEquals(0, $draft['projection']['groups']['Other channels']['recorded']);
        $this->assertEquals(50, $draft['projection']['total']);
        $this->assertEquals(68, $run->fresh()->total_payout);
        $this->assertEquals(100, $loan->fresh()->remaining_balance);

        $page = Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->getRouteKey()])
            ->assertSee('VCX payroll · Breaks + Cards')->assertSee('Expected net payout')
            ->assertSee('Recorded before expected withholding: $60.00')
            ->assertSee('Signed payroll ledger corrections')->assertSee('−$10.00')
            ->assertSee('Included tips')->assertSee('$13.00');
        $this->assertMatchesRegularExpression('/data-vx-pair-payout>\\$50\\.00</', $page->html());

        app(PayoutService::class)->finalizeBatch($run, true);
        $run->refresh();
        $closed = $service->forRun($run);
        $this->assertNull($closed['projection']);
        $this->assertEquals($pair, $closed['groups']['Breaks + Cards']);
        $this->assertEquals(50, $closed['total']['recorded']);
        $this->assertEquals(97, $loan->fresh()->remaining_balance);
        $this->assertDatabaseHas('pay_run_ledger_charges',['whatnot_ledger_entry_id'=>$credit,'status'=>'deducted','deducted_amount'=>-5]);
        $this->assertDatabaseHas('pay_run_ledger_charges',['whatnot_ledger_entry_id'=>$carried,'status'=>'carried']);
        $closedPage = Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->getRouteKey()])
            ->assertSee('Recorded net payout')->assertDontSee('Recorded before expected withholding');
        $this->assertMatchesRegularExpression('/data-vx-pair-payout>\\$50\\.00</', $closedPage->html());
    }

    public function test_vcx_pure_personal_ledger_credit_matches_current_finalizer_without_inventing_a_payout(): void
    {
        $member = $this->member('VCX credit-only fixture', $this->vcx);
        $member->forceFill(['ledger_charge_policy' => 'deduct'])->save();
        $run = $this->runWithPay($member, 50);
        $run->payouts()->firstOrFail()->forceFill(['whatnot_channel_id' => $this->channel->id, 'tips_included' => 5])->save();
        $credit = $this->ledger(10, $member, 'correction');
        $run->recalculateTotal();
        $this->charges->sync($run);

        // The existing payroll plan offsets deductions with credits, but
        // clamps net withholding at zero rather than increasing pay.
        $service = app(\App\Services\VcxPayRunReconciliation::class);
        $draft = $service->forRun($run);
        $this->assertEquals(50, $draft['projection']['groups']['Breaks + Cards']['recorded']);
        $this->assertEquals(0, $draft['projection']['groups']['Breaks + Cards']['ledger']);
        $this->assertEquals(5, $draft['projection']['groups']['Breaks + Cards']['tips']);

        app(PayoutService::class)->finalizeBatch($run, true);
        $closed = $service->forRun($run->fresh());
        $this->assertEquals($draft['projection']['groups']['Breaks + Cards'], $closed['groups']['Breaks + Cards']);
        $this->assertDatabaseHas('pay_run_ledger_charges',['whatnot_ledger_entry_id'=>$credit,'status'=>'deducted','deducted_amount'=>-10]);
        $this->assertEquals(50, $run->fresh()->total_payout);
    }

    public function test_vcx_chargebacks_come_off_the_channel_not_the_streamer(): void
    {
        $nat = $this->member('Natbat', $this->vcx);
        $show = Show::create(['whatnot_channel_id' => $this->channel->id, 'title' => 'Natbat breaks', 'show_date' => now()->toDateString(),
            'gross_revenue' => 600, 'whatnot_net' => 500, 'tips' => 0, 'units_sold' => 5, 'show_duration' => 120, 'status' => 'reconciled', 'created_by' => $this->owner->id]);
        $show->streamers()->attach($nat->id, ['is_primary' => true]);
        $run = WeeklyPayoutBatch::create(['business_id' => $this->vcx->id, 'week_start' => now()->subDays(6)->toDateString(),
            'week_end' => now()->toDateString(), 'status' => 'draft']);
        Payout::create(['show_id' => $show->id, 'streamer_id' => $nat->id, 'weekly_payout_batch_id' => $run->id, 'payout_type' => 'shift_share',
            'calculated_payout' => 100, 'gross_show_revenue' => 0, 'owner_fee_deducted' => 0, 'tips_included' => 0, 'status' => 'draft']);
        $this->ledger(-15, $nat, 'shipping', 'approved', null, $show);
        $this->ledger(-5, $nat, 'refunds', 'approved', null, $show);

        $this->charges->sync($run);
        $this->assertSame(0, PayRunLedgerCharge::count());
        $this->assertEqualsWithDelta(100, app(PayoutService::class)->previewFinalization($run)['net'], 0.001);

        $net = app(\App\Services\BusinessChannelNet::class)->between($this->vcx->id, now()->subDays(6)->toDateString(), now()->toDateString());
        $this->assertEqualsWithDelta(20, $net['chargebacks'], 0.001);
        $this->assertEqualsWithDelta(480, $net['total_after_chargebacks'], 0.001);
        $this->assertEqualsWithDelta(20, $net['pair']['chargebacks'], 0.001);

        $transfer = \App\Support\BusinessTransfer::forRun($run);
        $this->assertEqualsWithDelta(20, $transfer['chargebacks'], 0.001);
        $this->assertEqualsWithDelta(380, $transfer['business_revenue'], 0.001);

        Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->getRouteKey()])
            ->assertSee('Ledger chargebacks (charged to the channel)')->assertSee('$480.00')
            ->assertDontSee('Chargebacks −$')
            ->assertSee('View all 2 ledger chargebacks');

        // The popup lists each charge with its channel, show and host.
        $lines = app(\App\Services\BusinessChannelNet::class)->chargebackLines($this->vcx->id, now()->subDays(6)->toDateString(), now()->toDateString());
        $this->assertCount(2, $lines);
        $this->assertSame(['Natbat breaks', 'Natbat'], [$lines[0]['show'], $lines[0]['streamer']]);
        $this->assertEqualsWithDelta(20, array_sum(array_column($lines, 'amount')), 0.001);
        $this->assertSame([], app(\App\Services\BusinessChannelNet::class)->chargebackLines($this->estill->id, now()->subDays(6)->toDateString(), now()->toDateString()));

        $page = Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->getRouteKey()])
            ->mountAction('channelChargebacks', ['channel' => $this->channel->name])->assertHasNoErrors();
        $html = implode('', $page->effects['partials'] ?? []);
        $this->assertStringContainsString('Natbat breaks', $html);
        $this->assertStringContainsString('All channels', $html);
    }

    public function test_vcx_channel_corrections_exclude_personal_postings_and_marketplace_conflicts_and_show_signed_credit(): void
    {
        $host = $this->member('Channel default', $this->vcx);
        $personal = $this->member('Personal deductions', $this->vcx);
        $personal->forceFill(['ledger_charge_policy' => 'deduct'])->save();
        $old = $this->member('Previously charged', $this->vcx);
        $old->forceFill(['ledger_charge_policy' => 'track'])->save();
        $show = Show::create(['whatnot_channel_id'=>$this->channel->id, 'title'=>'VCX mixed correction fixture',
            'show_date'=>now()->toDateString(), 'whatnot_net'=>500, 'status'=>'reconciled','created_by'=>$this->owner->id]);
        $show->streamers()->attach($host->id,['is_primary'=>true]);

        $debit = $this->ledger(-15, $host, 'shipping', 'approved', null, $show);
        $credit = $this->ledger(25, $host, 'correction', 'approved', null, $show);
        $personalId = $this->ledger(-7, $personal, 'shipping', 'approved', null, $show);
        $posted = $this->ledger(-9, $old, 'shipping', 'approved', null, $show);
        $marketId = $this->ledger(-11, $host, 'refunds', 'approved', null, $show);

        $run = WeeklyPayoutBatch::create(['business_id'=>$this->vcx->id,
            'week_start'=>now()->subDays(6)->toDateString(), 'week_end'=>now()->toDateString(), 'status'=>'draft']);
        PayRunLedgerCharge::create(['weekly_payout_batch_id'=>$run->id,'streamer_id'=>$old->id,
            'whatnot_ledger_entry_id'=>$posted,'show_id'=>$show->id,'category'=>'shipping',
            'ledger_amount'=>-9,'amount'=>9,'status'=>'deducted','deducted_amount'=>9]);

        $marketOrder = DB::table('marketplace_orders')->insertGetId([
            'whatnot_channel_id'=>$this->channel->id,
            'whatnot_order_id'=>DB::table('whatnot_ledger_entries')->where('id',$marketId)->value('whatnot_order_id'),
            'snapshot_id'=>1,'status'=>'completed',
        ]);
        (new Payout)->forceFill(['weekly_payout_batch_id'=>$run->id,'streamer_id'=>$host->id,
            'marketplace_order_id'=>$marketOrder,'marketplace_component'=>'sale','payout_type'=>'profit_share',
            'calculated_payout'=>12,'status'=>'draft'])->save();
        $run->recalculateTotal();
        $run->update(['status'=>'finalized']);

        $report = app(\App\Services\BusinessChannelNet::class);
        $from = now()->subDays(6)->toDateString();
        $until = now()->toDateString();
        $result = $report->between($this->vcx->id,$from,$until);
        $this->assertEquals(-10,$result['chargebacks']); // debit 15 less reversal 25
        $this->assertEquals(510,$result['total_after_chargebacks']);
        $this->assertEquals(1,$result['marketplace_conflicts']);
        $lines = collect($report->chargebackLines($this->vcx->id,$from,$until))->keyBy('id');
        $this->assertCount(2,$lines);
        $this->assertEquals(15,$lines[$debit]['amount']);
        $this->assertEquals(-25,$lines[$credit]['amount']);
        $this->assertFalse($lines->has($personalId));
        $this->assertFalse($lines->has($posted));
        $this->assertFalse($lines->has($marketId));
        $this->assertEquals(-10,\App\Support\BusinessTransfer::chargebacksForShows([$show->id]));
        $this->assertSame('+$10.00',\App\Services\VcxBusinessLedgerCorrections::signedImpact(-10));
        $this->assertSame('−$15.00',\App\Services\VcxBusinessLedgerCorrections::signedImpact(15));
        $this->assertSame('$0.00',\App\Services\VcxBusinessLedgerCorrections::signedImpact(0));
        $this->assertEquals(12,$run->fresh()->total_payout);
        $this->assertDatabaseHas('pay_run_ledger_charges',['whatnot_ledger_entry_id'=>$posted,'status'=>'deducted','deducted_amount'=>9]);
    }

    public function test_estill_chargebacks_do_not_also_come_off_the_business(): void
    {
        $ed = $this->member('Estill Ed', $this->estill);
        $show = Show::create(['whatnot_channel_id' => $this->channel->id, 'title' => 'Ed breaks', 'show_date' => now()->toDateString(),
            'gross_revenue' => 600, 'whatnot_net' => 500, 'tips' => 0, 'units_sold' => 5, 'show_duration' => 120, 'status' => 'reconciled', 'created_by' => $this->owner->id]);
        $show->streamers()->attach($ed->id, ['is_primary' => true]);
        $this->ledger(-15, $ed, 'shipping', 'approved', null, $show);

        $this->assertEqualsWithDelta(0, \App\Support\BusinessTransfer::chargebacksForShows([$show->id]), 0.001);
        $net = app(\App\Services\BusinessChannelNet::class)->between($this->estill->id, now()->subDays(6)->toDateString(), now()->toDateString());
        $this->assertEqualsWithDelta(0, $net['chargebacks'], 0.001);
    }

    public function test_people_outside_estill_are_never_charged(): void
    {
        $nat = $this->member('Natbat', $this->vcx);
        $run = $this->runWithPay($nat, 100);
        $this->ledger(-12.50, $nat);

        $this->charges->sync($run);

        $this->assertSame(0, PayRunLedgerCharge::count());
    }

    public function test_charges_never_take_pay_below_zero_and_the_rest_moves_to_the_next_run(): void
    {
        $ed = $this->member('Estill Ed', $this->estill);
        $run = $this->runWithPay($ed, 30);
        $first = $this->ledger(-20, $ed, 'shipping', 'approved', now()->subHours(3)->toDateTimeString());
        $second = $this->ledger(-25, $ed, 'shipping', 'approved', now()->subHours(2)->toDateTimeString());
        $this->charges->sync($run);

        $preview = app(PayoutService::class)->previewFinalization($run);
        $this->assertEqualsWithDelta(20, $preview['ledger'], 0.001);
        $this->assertEqualsWithDelta(10, $preview['net'], 0.001);

        app(PayoutService::class)->finalizeBatch($run, force: true);

        $this->assertSame('deducted', PayRunLedgerCharge::where('whatnot_ledger_entry_id', $first)->value('status'));
        $this->assertSame('carried', PayRunLedgerCharge::where('whatnot_ledger_entry_id', $second)->value('status'));
        $payout = $run->payouts()->first();
        $this->assertEqualsWithDelta(10, (float) $payout->calculated_payout, 0.001);
        $this->assertEqualsWithDelta(20, (float) $payout->ledger_charges_deducted, 0.001);

        $uncharged = app(LedgerChargeReport::class)
            ->uncharged($run->week_start->toDateString(), $run->week_end->toDateString(), $ed->id)->sole();
        $this->assertEquals($second, $uncharged->id);
        $this->assertSame('Carried forward', $uncharged->report_status);
        $this->assertSame(-25.0, $uncharged->remaining_amount);

        // The next run picks up the one that did not fit — and not the one already taken.
        $next = WeeklyPayoutBatch::create(['business_id' => $this->estill->id, 'week_start' => now()->addDay()->toDateString(),
            'week_end' => now()->addDays(7)->toDateString(), 'status' => 'draft']);
        Payout::create(['streamer_id' => $ed->id, 'weekly_payout_batch_id' => $next->id, 'payout_type' => 'shift_share',
            'calculated_payout' => 100, 'gross_show_revenue' => 0, 'owner_fee_deducted' => 0, 'tips_included' => 0, 'status' => 'draft']);
        $this->charges->sync($next);
        $this->assertSame([$second], PayRunLedgerCharge::where('weekly_payout_batch_id', $next->id)->pluck('whatnot_ledger_entry_id')->all());
    }

    public function test_a_charge_can_be_edited_or_removed_on_the_draft_and_is_kept_with_its_note(): void
    {
        $ed = $this->member('Estill Ed', $this->estill);
        $run = $this->runWithPay($ed, 100);
        $edit = $this->ledger(-40, $ed);
        $waive = $this->ledger(-15, $ed);
        $this->charges->sync($run);
        $editRow = PayRunLedgerCharge::where('whatnot_ledger_entry_id', $edit)->firstOrFail();
        $waiveRow = PayRunLedgerCharge::where('whatnot_ledger_entry_id', $waive)->firstOrFail();

        Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->getRouteKey()])
            ->assertSee('Chargebacks −$55.00')
            ->callAction('editLedgerCharge', ['amount' => 25, 'reason' => 'Split with the house'], ['charge_id' => $editRow->id])
            ->assertHasNoActionErrors()
            ->callAction('removeLedgerCharge', ['reason' => 'Whatnot refunded it'], ['charge_id' => $waiveRow->id])
            ->assertHasNoActionErrors()
            ->assertSee('Chargebacks −$25.00')
            ->assertSee('Whatnot refunded it');

        $this->assertSame('removed', $waiveRow->fresh()->status);
        $this->assertEqualsWithDelta(25, (float) $editRow->fresh()->amount, 0.001);
        $this->assertTrue(\Spatie\Activitylog\Models\Activity::where('description', 'Ledger chargeback removed')->exists());

        // The run keeps a history of what changed, by whom and why.
        $page = Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->getRouteKey()]);
        $titles = collect($page->instance()->history())->pluck('title');
        $this->assertContains('Chargeback edited', $titles);
        $this->assertContains('Chargeback removed', $titles);
        $page->assertSee('Whatnot refunded it');
        $page->assertSee('Split with the house');

        // Removed stays removed: a later sync does not bring it back.
        $this->charges->sync($run);
        $this->assertSame('removed', $waiveRow->fresh()->status);

        // ...until someone puts it back.
        Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->getRouteKey()])->call('restoreLedgerCharge', $waiveRow->id)->assertHasNoErrors();
        $this->assertSame('pending', $waiveRow->fresh()->status);
        Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->getRouteKey()])
            ->callAction('removeLedgerCharge', ['reason' => 'Whatnot refunded it'], ['charge_id' => $waiveRow->id]);

        app(PayoutService::class)->finalizeBatch($run, force: true);
        $this->assertEqualsWithDelta(75, (float) $run->payouts()->first()->calculated_payout, 0.001);
        // Automatic line amounts are the run itself, not changes: they stay out of History.
        $titles = collect(Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->getRouteKey()])->instance()->history())->pluck('title');
        $this->assertContains('Marked Finalized', $titles);
        $this->assertEmpty($titles->filter(fn ($t) => str_starts_with($t, 'Pay line') || str_starts_with($t, 'Pay changed')));
    }

    public function test_uncharged_report_tracks_finalized_partial_deductions_and_exports_only_matching_rows(): void
    {
        $this->freezeTime();
        $ed = $this->member('  =LedgerFixture', $this->estill);
        $run = $this->runWithPay($ed, 100);
        $date = $run->week_end->toDateString();
        $timestamp = $date.' 11:30:00';
        $partial = $this->ledger(-40, $ed, when: $timestamp);
        $settled = $this->ledger(-10, $ed, when: $timestamp);
        $waived = $this->ledger(-15, $ed, when: $timestamp);
        $credit = $this->ledger(5, $ed, when: $timestamp);
        $this->charges->sync($run);
        PayRunLedgerCharge::where('whatnot_ledger_entry_id', $partial)->firstOrFail()
            ->update(['amount' => 25, 'edited' => true, 'reason' => 'House split']);
        PayRunLedgerCharge::where('whatnot_ledger_entry_id', $waived)->firstOrFail()
            ->update(['status' => 'removed', 'reason' => 'Waived']);

        $report = app(LedgerChargeReport::class);
        $draft = $report->uncharged($date, $date, $ed->id)->keyBy('id');
        $this->assertSame('Pending draft', $draft[$partial]->report_status);
        $this->assertSame(0.0, $draft[$partial]->deducted_amount);
        $this->assertSame(-40.0, $draft[$partial]->remaining_amount);

        app(PayoutService::class)->finalizeBatch($run, force: true);
        $final = $report->uncharged($date, $date, $ed->id)->keyBy('id');
        $this->assertArrayNotHasKey($settled, $final->all());
        $this->assertArrayNotHasKey($credit, $final->all());
        $this->assertSame('Waived', $final[$waived]->report_status);
        $this->assertSame('Partially deducted', $final[$partial]->report_status);
        $this->assertSame(25.0, $final[$partial]->deducted_amount);
        $this->assertSame(-15.0, $final[$partial]->remaining_amount);

        $track = $this->member('Tracked fixture', $this->vcx);
        $track->update(['ledger_charge_policy' => 'track']);
        $this->ledger(-50, $track, when: $timestamp);
        $this->ledger(-60, $ed, when: $run->week_end->copy()->addDay()->toDateString().' 11:30:00');
        $this->channel->update(['name' => '+Channel, Inc']);

        $page = Livewire::test(UnchargedLedgers::class)
            ->set('from', $date)
            ->set('until', $date)
            ->assertSee('Total undeducted')->assertSee('All entries (2)')
            ->set('channel', 'Other channel')->assertSee('No matching entries.')
            ->set('channel', '+Channel, Inc')->set('search', 'WAIVED')
            ->assertSee('All entries (1)')->assertSee('−$15.00')
            ->call('sortBy', 'amount')->assertSet('ascending', true)
            ->set('search', '')->set('streamer', (string) $ed->id)
            ->assertSee('Partially deducted')
            ->set('status', 'Partially deducted');

        $expected = 'Ledger ID,Date (UTC),Streamer,Channel,Show,Status,Signed ledger amount,Finalized payroll deduction,Signed undeducted amount';
        $csv = fopen('php://temp', 'w+');
        fputcsv($csv, explode(',', $expected), escape: '');
        fputcsv($csv, [$partial, $timestamp, "'  =LedgerFixture", "'+Channel, Inc", '',
            'Partially deducted', '-40.00', '25.00', '-15.00'], escape: '');
        rewind($csv);
        $page->call('export')->assertFileDownloaded('uncharged-ledgers.csv', stream_get_contents($csv));
        fclose($csv);

        $page->set('status', 'unknown')->assertHasErrors('status')->call('export')->assertNoFileDownloaded();
        $page->set('status', '')->set('until', 'invalid')->assertHasErrors('until')->call('export')->assertNoFileDownloaded();

        $ed->update(['business_id' => $this->vcx->id]);
        $historical = $report->uncharged($date, $date, $ed->id)->keyBy('id');
        $this->assertSame(-15.0, $historical[$partial]->remaining_amount);
        $this->assertSame('Partially deducted', $historical[$partial]->report_status);
    }

    public function test_track_only_keeps_an_approved_ledger_visible_without_deducting_it(): void
    {
        $host = $this->member('Track-only fixture', $this->vcx);
        $host->forceFill(['ledger_charge_policy' => 'track'])->save();
        $run = $this->runWithPay($host, 100);
        $line = $this->ledger(-15, $host);
        $this->ledger(-50, $host, 'shipping', 'pending');

        $this->charges->sync($run);
        $this->charges->sync($run);

        $this->assertSame(0, $this->charges->rows($run)->count());
        $report = app(\App\Services\LedgerChargeReport::class);
        $entries = $report->query($run->week_start->toDateString(), $run->week_end->toDateString(), $host->id)->pluck('le.id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([$line], $entries);
        $reported = $report->lines($run->week_start->toDateString(), $run->week_end->toDateString(), $host->id, null, 1, 10)->sole();
        $this->assertNull($reported->pay_status);
        $this->assertNull($reported->pay_run_id);
        $uncharged = $report->uncharged($run->week_start->toDateString(), $run->week_end->toDateString(), $host->id)->sole();
        $this->assertSame($line, (int) $uncharged->id);
        $this->assertSame('Track only', $uncharged->report_status);
        $this->assertSame(0.0, $uncharged->deducted_amount);
        $this->assertSame(-15.0, $uncharged->remaining_amount);
        $this->assertEqualsWithDelta(100, app(PayoutService::class)->previewFinalization($run)['net'], 0.001);
    }

    public function test_finalized_charge_remains_in_history_after_streamer_changes_business(): void
    {
        $host = $this->member('Historical charge fixture', $this->estill);
        $run = $this->runWithPay($host, 100);
        $entry = $this->ledger(-15, $host);
        $this->charges->sync($run);
        app(PayoutService::class)->finalizeBatch($run, force: true);

        $host->update(['business_id' => $this->vcx->id]);
        $report = app(\App\Services\LedgerChargeReport::class);
        $line = $report->lines($run->week_start->toDateString(), $run->week_end->toDateString(), $host->id, null, 1, 10)->sole();

        $this->assertEquals($entry, $line->id);
        $this->assertSame('deducted', $line->pay_status);
        $this->assertSame(15.0, $line->pay_amount);
        $this->assertEqualsWithDelta(85, (float) $run->payouts()->sole()->calculated_payout, 0.001);
    }

    public function test_switching_to_track_only_prevents_an_edited_pending_charge_from_reducing_pay(): void
    {
        $host = $this->member('Previously charged fixture', $this->estill);
        $run = $this->runWithPay($host, 100);
        $line = $this->ledger(-15, $host);
        $this->charges->sync($run);
        $charge = PayRunLedgerCharge::where('whatnot_ledger_entry_id', $line)->firstOrFail();
        $this->charges->edit($charge, 10, 'Synthetic manual edit');

        $host->forceFill(['ledger_charge_policy' => 'track'])->save();
        $this->charges->sync($run);
        $this->assertTrue($charge->fresh()->edited);
        $preview = app(PayoutService::class)->previewFinalization($run);
        $this->assertEqualsWithDelta(0, $preview['ledger'], 0.001);
        $this->assertEqualsWithDelta(100, $preview['net'], 0.001);

        app(PayoutService::class)->finalizeBatch($run, force: true);
        $payout = $run->payouts()->firstOrFail();
        $this->assertEqualsWithDelta(100, (float) $payout->calculated_payout, 0.001);
        $this->assertEqualsWithDelta(0, (float) $payout->ledger_charges_deducted, 0.001);
        $this->assertNotSame('deducted', $charge->fresh()->status);
    }

    public function test_the_streamer_sees_where_each_charge_stands_on_their_own_page(): void
    {
        $user = User::factory()->create();
        $ed = $this->member('Estill Ed', $this->estill);
        $ed->update(['user_id' => $user->id]);
        $run = $this->runWithPay($ed, 100);
        $this->ledger(-12.50, $ed);
        $this->charges->sync($run);

        $this->actingAs($user);
        Livewire::test(LedgerCharges::class, ['lockedStreamerId' => $ed->id])
            ->assertSee('On pay run');
    }

    public function test_reopening_preserves_edited_and_waived_charges_without_double_deduction(): void
    {
        $ed = $this->member('Reopened payroll fixture', $this->estill);
        $run = $this->runWithPay($ed, 100);
        $edited = $this->ledger(-40, $ed);
        $waived = $this->ledger(-15, $ed);
        $this->charges->sync($run);
        $charge = PayRunLedgerCharge::where('whatnot_ledger_entry_id', $edited)->firstOrFail();
        $waiver = PayRunLedgerCharge::where('whatnot_ledger_entry_id', $waived)->firstOrFail();
        $this->charges->edit($charge, 25, 'House split');
        $this->charges->remove($waiver, 'Waived');
        $service = app(PayoutService::class);
        $service->finalizeBatch($run, force: true);
        $this->assertEqualsWithDelta(75, (float) $run->payouts()->sole()->calculated_payout, 0.001);
        $service->undoFinalization($run->fresh(), 'Correct shipment count');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('pending', $charge->fresh()->status);
        $this->assertEqualsWithDelta(25, (float) $charge->fresh()->amount, 0.001);
        $this->assertSame('House split', $charge->fresh()->reason);
        $this->assertSame('removed', $waiver->fresh()->status);
        $this->assertEqualsWithDelta(100, (float) $run->payouts()->sole()->calculated_payout, 0.001);
        $this->assertEqualsWithDelta(0, (float) $ed->fresh()->total_earnings_due, 0.001);
        $this->charges->sync($run->fresh());
        $service->finalizeBatch($run->fresh(), force: true);
        $this->assertEqualsWithDelta(75, (float) $run->payouts()->sole()->calculated_payout, 0.001);
        $this->assertEqualsWithDelta(75, (float) $ed->fresh()->total_earnings_due, 0.001);
        $this->assertSame('deducted', $charge->fresh()->status);
        $this->assertSame('removed', $waiver->fresh()->status);
    }
}
