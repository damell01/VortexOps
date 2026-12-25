<?php

namespace Tests\Feature\Businesses;

use App\Models\Business;
use App\Models\Payout;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use App\Services\PayoutService;
use App\Support\BusinessTransfer;
use App\Support\PaymentStructure;
use App\Support\PayRunSchedules;
use App\Support\UserPayFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Estill Distribution's two kinds of streamer, its monthly tips and the
 * transfer to its separate account.
 */
class EstillPayrollTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private WhatnotChannel $channel;
    private Business $estill;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email' => 'dbellcreations@gmail.com']);
        $this->actingAs($this->owner);
        $this->channel = WhatnotChannel::create(['name' => 'Estill Cards', 'status' => 'active']);
        $this->estill = Business::where('short_name', 'Estill')->firstOrFail();

        PaymentStructure::saveDefaults('streamer', [
            'payout_type' => 'sales_split', 'payout_cadence' => 'weekly', 'house_cut_percentage' => 20,
            'sales_split_basis' => 'net', 'include_tips' => true,
        ], $this->estill->id);
    }

    private function member(string $name, array $overrides = []): Streamer
    {
        $member = Streamer::create([
            'name' => $name, 'member_type' => 'streamer', 'streamer_type' => 'in_house', 'status' => 'active',
            'business_id' => $this->estill->id, 'compensation_override_fields' => [],
        ]);
        if ($overrides) {
            PaymentStructure::saveOverrides($member, $overrides);
        }

        return $member->fresh();
    }

    private function show(Streamer $streamer, array $extra = []): Show
    {
        $show = Show::create($extra + [
            'whatnot_channel_id' => $this->channel->id, 'title' => "Show with {$streamer->name}",
            'show_date' => now()->toDateString(), 'gross_revenue' => 1200, 'whatnot_net' => 1000, 'tips' => 0,
            'status' => 'reconciled', 'created_by' => $this->owner->id,
        ]);
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);

        return $show->load('streamers');
    }

    private function hourlyStreamer(array $extra = []): Streamer
    {
        return $this->member('Estill Hourly', $extra + [
            'payout_type' => 'shift_share', 'hourly_rate' => 20, 'pwe_rate' => 1, 'label_rate' => 2,
            'payout_percentage' => 10, 'burden_rate_type' => 'flat', 'burden_rate_value' => 50, 'include_tips' => false,
        ]);
    }

    public function test_hourly_streamer_is_paid_hours_shipments_and_a_share_of_what_is_left(): void
    {
        $streamer = $this->hourlyStreamer();
        $show = $this->show($streamer);
        StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'admin_approved',
            'hours_streamed' => 4, 'product_cost' => 300, 'pwe_count' => 10, 'label_count' => 5, 'number_of_shipments' => 15]);

        $lines = collect(app(PayoutService::class)->calculateForShow($show->fresh('streamers')))->keyBy('payout_type');

        // Hourly 4 × $20 = $80. Shipments 10 × $1 + 5 × $2 = $20 — wages, paid weekly.
        // Share: ($1,000 − $300 − $50 − $80 − $20) = $550 × 10% = $55 — paid on the profit-share run, like VCX.
        $share = $lines['shift_share'];
        $wages = $lines['show_hours'];
        $this->assertEqualsWithDelta(55.00, (float) $share->calculated_payout, 0.001);
        $this->assertEqualsWithDelta(550.00, (float) $share->net_revenue_basis, 0.001);
        $this->assertStringContainsString('$550.00 × 10% = $55.00', $share->calculation_notes);
        $this->assertEqualsWithDelta(100.00, (float) $wages->calculated_payout, 0.001);
        $this->assertSame(10, $wages->pwe_count);
        $this->assertSame(5, $wages->label_count);
        $this->assertSame('share', PayRunSchedules::kindOf($share));
        $this->assertSame('wages', PayRunSchedules::kindOf($wages));
    }

    public function test_wage_only_line_discloses_shipment_uncertainty_without_changing_pay_or_duplicating_combined_note(): void
    {
        $streamer = $this->hourlyStreamer();
        $show = $this->show($streamer);
        StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'admin_approved',
            'hours_streamed' => 4, 'product_cost' => 300, 'pwe_count' => null, 'label_count' => null, 'number_of_shipments' => 7]);
        foreach ([
            ['s1', 'Plain White Envelope'],
            ['s1', 'USPS Ground Advantage'],
            ['s2', 'Plain White Envelope'],
            ['s3', null],
        ] as [$id, $shippingService]) {
            $show->shipments()->create(['status' => 'label_created', 'raw_payload' => array_filter(['shipment_id' => $id, 'shipping_service' => $shippingService])]);
        }

        $service = app(PayoutService::class);
        $show = $show->fresh('streamers');
        $warnings = [
            '1 with no known shipping service counted as packages',
            '1 with conflicting shipping services counted as packages',
            'shipment count used 3 differs from report total 7',
        ];

        // Real calculation and saved show_hours line, which a wage-only pay
        // run displays independently of the shift_share line.
        $lines = collect($service->calculateForShow($show))->keyBy('payout_type');
        $wages = $lines['show_hours']->fresh();
        $share = $lines['shift_share']->fresh();
        $this->assertSame('wages', PayRunSchedules::kindOf($wages));
        $this->assertSame(1, $wages->pwe_count);
        $this->assertSame(2, $wages->label_count);
        $this->assertEqualsWithDelta(85.00, (float) $wages->calculated_payout, 0.001);
        $this->assertEqualsWithDelta(56.50, (float) $share->calculated_payout, 0.001);
        foreach ($warnings as $warning) {
            $this->assertStringContainsString($warning, $wages->calculation_notes);
            $this->assertStringContainsString($warning, $share->calculation_notes);
        }

        // The estimate uses the same calculation engine and displays both
        // lines. Each warning is present once, not twice.
        $estimate = $service->payForShow($show, $streamer, collect());
        $this->assertSame(141.50, $estimate['amount']);
        foreach ($warnings as $warning) {
            $this->assertSame(1, substr_count($estimate['notes'], $warning));
        }

        // In-memory paid records exercise the read-back path without
        // changing any saved status or run.
        $wages->status = 'paid';
        $share->status = 'paid';
        $wageOnly = $service->payForShow($show, $streamer, collect([$wages]));
        $combined = $service->payForShow($show, $streamer, collect([$wages, $share]));
        $this->assertSame(85.00, $wageOnly['amount']);
        $this->assertSame(141.50, $combined['amount']);
        foreach ($warnings as $warning) {
            $this->assertStringContainsString($warning, $wageOnly['notes']);
            $this->assertSame(1, substr_count($combined['notes'], $warning));
        }
    }

    public function test_a_burden_can_be_a_percentage_of_net_sales(): void
    {
        $streamer = $this->hourlyStreamer(['burden_rate_type' => 'percentage', 'burden_rate_value' => 5]);
        $show = $this->show($streamer);
        StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'admin_approved',
            'hours_streamed' => 4, 'product_cost' => 300, 'pwe_count' => 10, 'label_count' => 5]);

        $lines = collect(app(PayoutService::class)->calculateForShow($show->fresh('streamers')))->keyBy('payout_type');

        // Burden 5% of $1,000 = $50, so the same $55 share.
        $this->assertEqualsWithDelta(55.00, (float) $lines['shift_share']->calculated_payout, 0.001);
    }

    public function test_a_show_that_does_not_cover_its_costs_pays_no_share(): void
    {
        $streamer = $this->hourlyStreamer();
        $show = $this->show($streamer, ['whatnot_net' => 200]);
        StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'admin_approved',
            'hours_streamed' => 4, 'product_cost' => 300, 'pwe_count' => 10, 'label_count' => 5]);

        $lines = collect(app(PayoutService::class)->calculateForShow($show->fresh('streamers')))->keyBy('payout_type');

        $this->assertEqualsWithDelta(0.00, (float) $lines['shift_share']->calculated_payout, 0.001);
        $this->assertStringContainsString('no share', $lines['shift_share']->calculation_notes);
        $this->assertEqualsWithDelta(100.00, (float) $lines['show_hours']->calculated_payout, 0.001);
    }

    public function test_a_special_show_can_keep_a_different_percent_from_an_independent_streamer(): void
    {
        $streamer = $this->member('Independent', ['include_tips' => false]);
        $usual = $this->show($streamer);
        $special = $this->show($streamer, ['title' => 'Special', 'house_cut_override' => 35]);

        [$normal] = app(PayoutService::class)->calculateForShow($usual);
        [$override] = app(PayoutService::class)->calculateForShow($special);

        $this->assertEqualsWithDelta(800.00, (float) $normal->calculated_payout, 0.001);
        $this->assertEqualsWithDelta(650.00, (float) $override->calculated_payout, 0.001);
        $this->assertStringContainsString("this show's %", $override->calculation_notes);
    }

    public function test_tips_go_on_their_own_line_when_the_business_pays_them_monthly(): void
    {
        $this->estill->update(['tips_monthly' => true]);
        $streamer = $this->member('Tipped');
        $show = $this->show($streamer, ['tips' => 40]);

        $lines = collect(app(PayoutService::class)->calculateForShow($show))->keyBy('payout_type');

        $this->assertEqualsWithDelta(800.00, (float) $lines['sales_split']->calculated_payout, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $lines['sales_split']->tips_included, 0.001);
        $this->assertEqualsWithDelta(40.00, (float) $lines['show_tips']->calculated_payout, 0.001);
        $this->assertSame('tips', PayRunSchedules::kindOf($lines['show_tips']));

        // Wages runs leave the tips for the Tips run, which pays nothing else;
        // "All pay at once" pays everything, tips included.
        $wages = PayRunSchedules::scopeToKind(Payout::query(), 'wages')->pluck('payout_type')->all();
        $all = PayRunSchedules::scopeToKind(Payout::query(), null)->pluck('payout_type')->sort()->values()->all();
        $tips = PayRunSchedules::scopeToKind(Payout::query(), 'tips')->pluck('payout_type')->all();
        $this->assertSame(['sales_split'], $wages);
        $this->assertSame(['sales_split', 'show_tips'], $all);
        $this->assertSame('wages', PayRunSchedules::kindOf($lines['sales_split']));
        $this->assertSame(['show_tips'], $tips);
    }

    public function test_report_exempt_sales_split_show_can_pass_sign_off(): void
    {
        $streamer=$this->member('Report Exempt');
        $streamer->update(['streamer_type'=>'remote']);
        $show=$this->show($streamer,['is_operational'=>true]);
        $run=WeeklyPayoutBatch::create(['week_start'=>now()->startOfWeek()->toDateString(),'week_end'=>now()->endOfWeek()->toDateString(),'status'=>'draft','business_id'=>$this->estill->id]);
        $service=app(PayoutService::class);
        foreach ($service->calculateForShow($show->fresh('streamers')) as $line) {
            $line->update(['weekly_payout_batch_id'=>$run->id]);
        }
        $this->assertNotEmpty($run->payouts()->get());
        $this->assertSame([], $service->signOffProblems($run));
    }

    public function test_tips_stay_on_the_weekly_line_otherwise(): void
    {
        $streamer = $this->member('Tipped Weekly');
        $show = $this->show($streamer, ['tips' => 40]);

        $lines = app(PayoutService::class)->calculateForShow($show);

        $this->assertCount(1, $lines);
        $this->assertEqualsWithDelta(840.00, (float) $lines[0]->calculated_payout, 0.001);
    }

    public function test_tips_approved_in_the_ledger_are_paid_when_the_show_has_none(): void
    {
        $streamer = $this->member('Ledger Tipped');
        $show = $this->show($streamer, ['tips' => 0]);
        foreach ([15, 10] as $i => $amount) {
            $id = \Illuminate\Support\Facades\DB::table('whatnot_ledger_entries')->insertGetId(['whatnot_channel_id' => $this->channel->id,
                'created_date' => now(), 'amount' => $amount, 'transaction_type' => 'Tip', 'status' => 'Completed', 'dedup_key' => 'tip'.$i,
                'created_at' => now(), 'updated_at' => now()]);
            \Illuminate\Support\Facades\DB::table('ledger_attributions')->insert(['whatnot_ledger_entry_id' => $id, 'category' => 'tips', 'target' => 'show',
                'show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'approved', 'reason' => 't',
                'created_at' => now(), 'updated_at' => now()]);
        }

        $lines = app(PayoutService::class)->calculateForShow($show);

        $this->assertCount(1, $lines);
        $this->assertEqualsWithDelta(825.00, (float) $lines[0]->calculated_payout, 0.001);
        $this->assertStringContainsString('+ $25 tips', (string) $lines[0]->calculation_notes);

        // The same tips on the show itself are not counted twice.
        $show->update(['tips' => 25]);
        $again = app(PayoutService::class)->calculateForShow($show->fresh());
        $this->assertEqualsWithDelta(825.00, (float) $again[0]->calculated_payout, 0.001);
    }

    public function test_approving_a_tip_puts_it_on_the_show_and_into_draft_pay(): void
    {
        $streamer = $this->member('Approved Tipper');
        $show = $this->show($streamer, ['tips' => 0]);
        $run = WeeklyPayoutBatch::create(['week_start' => now()->startOfWeek()->toDateString(), 'week_end' => now()->endOfWeek()->toDateString(),
            'status' => 'draft', 'business_id' => $this->estill->id]);
        app(PayoutService::class)->calculateForShow($show);
        Payout::where('show_id', $show->id)->update(['weekly_payout_batch_id' => $run->id]);

        $id = \Illuminate\Support\Facades\DB::table('whatnot_ledger_entries')->insertGetId(['whatnot_channel_id' => $this->channel->id,
            'created_date' => now(), 'amount' => 25, 'transaction_type' => 'Tip', 'status' => 'Completed', 'dedup_key' => 'tipx',
            'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('ledger_attributions')->insert(['whatnot_ledger_entry_id' => $id, 'category' => 'tips', 'target' => 'show',
            'show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'approved', 'reason' => 't', 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Services\LedgerAttributionService::class)->syncShowTips(\App\Models\WhatnotLedgerEntry::findOrFail($id));

        $this->assertEqualsWithDelta(25.0, (float) $show->fresh()->tips, 0.001);
        $this->assertEqualsWithDelta(825.0, (float) Payout::where('show_id', $show->id)->sum('calculated_payout'), 0.001);
    }

    public function test_a_monthly_tips_run_does_not_clash_with_weekly_runs(): void
    {
        WeeklyPayoutBatch::create(['week_start' => now()->startOfWeek()->toDateString(), 'week_end' => now()->endOfWeek()->toDateString(),
            'status' => 'draft', 'business_id' => $this->estill->id]);

        $tips = WeeklyPayoutBatch::create(['week_start' => now()->startOfMonth()->toDateString(), 'week_end' => now()->endOfMonth()->toDateString(),
            'status' => 'draft', 'business_id' => $this->estill->id, 'kind' => 'tips']);

        $this->assertTrue($tips->exists);
    }

    public function test_the_transfer_is_product_cost_plus_what_the_business_kept(): void
    {
        $streamer = $this->member('Independent', ['include_tips' => false]);
        $show = $this->show($streamer);
        StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'admin_approved', 'product_cost' => 300]);
        $run = WeeklyPayoutBatch::create(['week_start' => now()->startOfWeek()->toDateString(), 'week_end' => now()->endOfWeek()->toDateString(),
            'status' => 'draft', 'business_id' => $this->estill->id]);
        foreach (app(PayoutService::class)->calculateForShow($show) as $line) {
            $line->update(['weekly_payout_batch_id' => $run->id]);
        }

        $transfer = BusinessTransfer::forRun($run->fresh());

        // $300 product + ($1,000 net − $300 cost − $800 paid) = $200.
        $this->assertEqualsWithDelta(300.00, $transfer['product_cost'], 0.001);
        $this->assertEqualsWithDelta(-100.00, $transfer['business_revenue'], 0.001);
        $this->assertEqualsWithDelta(200.00, $transfer['transfer'], 0.001);
    }

    public function test_the_profile_pay_section_sets_up_an_hourly_streamer(): void
    {
        $streamer = $this->member('From Profile');

        UserPayFields::apply($streamer, [
            UserPayFields::MODEL => 'shift_share',
            UserPayFields::key('payout_percentage') => 12,
            UserPayFields::key('hourly_rate') => 18,
            UserPayFields::key('pwe_rate') => 0.75,
            UserPayFields::key('label_rate') => 1.5,
            UserPayFields::key('burden_rate_value') => 25,
        ]);

        $effective = PaymentStructure::resolve($streamer->fresh())['effective'];
        $this->assertSame('shift_share', $effective['payout_type']);
        $this->assertEqualsWithDelta(18.0, $effective['hourly_rate'], 0.001);
        $this->assertEqualsWithDelta(0.75, $effective['pwe_rate'], 0.001);
        $this->assertEqualsWithDelta(1.5, $effective['label_rate'], 0.001);
        $this->assertEqualsWithDelta(25.0, $effective['burden_rate_value'], 0.001);
        $this->assertSame('flat', $effective['burden_rate_type']);
    }

    public function test_the_businesses_board_describes_an_hourly_streamers_pay(): void
    {
        $this->assertSame('$20/hr + shipments + 10% share', app(\App\Filament\Pages\Businesses::class)->payLabel($this->hourlyStreamer()));
    }
}
