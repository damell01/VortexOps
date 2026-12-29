<?php

namespace Tests\Feature\Payroll;

use App\Models\Business;
use App\Models\Payout;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use App\Services\AdpExportService;
use App\Services\VcxPayRunReconciliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VcxPayRunReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_run_reconciles_split_pay_marketplace_tips_signed_adjustments_and_export(): void
    {
        $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));
        $business = Business::where('short_name', 'VCX')->firstOrFail();
        $member = Streamer::create(['name'=>'VCX fixture','business_id'=>$business->id,'status'=>'active']);
        $breaks = WhatnotChannel::create(['name'=>'VortexBreaks','status'=>'active']);
        $cards = WhatnotChannel::create(['name'=>'Vortex Cards','status'=>'active']);
        $shop = WhatnotChannel::create(['name'=>'Vortex Shop','status'=>'active']);
        $run = WeeklyPayoutBatch::create(['business_id'=>$business->id,'week_start'=>'2026-12-02','week_end'=>'2026-12-08','status'=>'draft']);
        $show = Show::withoutEvents(fn () => Show::create(['whatnot_channel_id'=>$breaks->id,'show_date'=>'2026-12-04','title'=>'Fixture show','status'=>'draft']));
        $market = DB::table('marketplace_orders')->insertGetId(['whatnot_channel_id'=>$cards->id,'whatnot_order_id'=>'vcx-fixture-market','snapshot_id'=>1,'status'=>'completed']);
        foreach ([
            ['show_hours', 60, 0, 0, 0, null, $show->id, null],
            ['shift_share', 100, 10, 0, 0, null, $show->id, null],
            ['show_tips', 15, 15, 0, 0, $cards->id, null, null],
            ['profit_share', 25, 0, 0, 0, $cards->id, null, $market],
            ['hourly', 10, 0, 0, 0, $shop->id, null, null],
            ['other_payment', 5, 0, 0, 0, null, null, null],
        ] as [$type,$pay,$tips,$loan,$ledger,$channel,$showId,$marketId]) {
            $line = new Payout;
            $line->forceFill(['weekly_payout_batch_id'=>$run->id,'streamer_id'=>$member->id,'payout_type'=>$type,
                'calculated_payout'=>$pay,'tips_included'=>$tips,'loan_repayment_deducted'=>$loan,'ledger_charges_deducted'=>$ledger,
                'whatnot_channel_id'=>$channel,'show_id'=>$showId,'marketplace_order_id'=>$marketId,
                'marketplace_component'=>$marketId ? 'sale' : null,'status'=>'draft'])->save();
        }
        $run->recalculateTotal();
        $service = app(VcxPayRunReconciliation::class);
        $draft = $service->forRun($run);
        $this->assertFalse($draft['closed']);
        $this->assertEquals(200, $draft['groups']['Breaks + Cards']['recorded']);
        $this->assertEquals(25, $draft['groups']['Breaks + Cards']['tips']);
        $this->assertEquals(25, $draft['groups']['Breaks + Cards']['marketplace']);
        $this->assertEquals(60, $draft['groups']['Breaks + Cards']['wages']);
        $this->assertEquals(90, $draft['groups']['Breaks + Cards']['share']);
        $this->assertEquals(215, $draft['total']['recorded']);
        $this->assertTrue($draft['matches_saved_total']);

        // Simulated persisted signed correction (credit) and deduction. This
        // tests historical reporting, not a change to the ledger posting policy.
        $run->payouts()->where('payout_type','shift_share')->update(['calculated_payout'=>88,'loan_repayment_deducted'=>5,'ledger_charges_deducted'=>7]);
        $run->payouts()->where('payout_type','show_hours')->update(['calculated_payout'=>63,'ledger_charges_deducted'=>-3]);
        $run->recalculateTotal();
        $run->update(['status'=>'finalized']);
        $closed = $service->forRun($run);
        $this->assertTrue($closed['closed']);
        $pair = $closed['groups']['Breaks + Cards'];
        $this->assertEquals(191, $pair['recorded']);
        $this->assertEquals(5, $pair['loans']);
        $this->assertEquals(4, $pair['ledger']);
        $this->assertEquals($pair['recorded'], $pair['wages']+$pair['share']+$pair['marketplace']+$pair['other']+$pair['tips']-$pair['loans']-$pair['ledger']);
        $this->assertEquals(206, $closed['total']['recorded']);
        $this->assertTrue($closed['matches_saved_total']);
        $csv = app(AdpExportService::class)->exportBatchCsv($run);
        $rows = array_map('str_getcsv', explode("\n", trim($csv)));
        array_shift($rows);
        $this->assertEquals(206, array_sum(array_column($rows, 5)));
        $export = new \App\Exports\PayoutsExport($run->payouts()->with(['show','streamer'])->get());
        $excelRows = $export->collection()->map(fn ($line) => $export->map($line))->all();
        $this->assertEquals(206, array_sum(array_column($excelRows, 7)));
        $this->assertEquals(25, array_sum(array_column($excelRows, 5)));
        $this->assertEquals(9, array_sum(array_column($excelRows, 6)));
        $this->assertEquals(190, array_sum(array_column($excelRows, 4)));
        $this->assertStringContainsString('Breaks + Cards payout total', view('filament.resources.weekly-payout-batch-resource.pages.partials.vcx-pay-reconciliation',compact('run'))->render());

        // Model a historical correction draft whose posting baseline is preserved.
        // The real preview detects this audit event and returns already-net lines.
        activity('pay_run')->performedOn($run)->withProperties([
            'pay_run_id' => $run->id,
            'lines' => $run->payouts()->get()->toArray(),
        ])->log('Pay run correction draft opened with preserved postings');
        $run->update(['status' => 'draft']);
        $reopened = $service->forRun($run);
        $this->assertEquals($closed['groups']['Breaks + Cards'], $reopened['projection']['groups']['Breaks + Cards']);
        $this->assertEquals(206, $reopened['projection']['total']);
        $this->assertEquals(206, $run->fresh()->total_payout);

        $contradictory = app(\App\Services\PayoutService::class)->previewFinalization($run);
        $contradictory['rows'][0]['net'] -= 1;
        $this->assertNull($service->forRun($run, $contradictory)['projection']);

    }

    public function test_monthly_tip_run_counts_only_its_own_pair_tips_and_hides_zero_breakdown(): void
    {
        $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));
        $business = Business::where('short_name', 'VCX')->firstOrFail();
        $member = Streamer::create(['name'=>'VCX monthly fixture','business_id'=>$business->id,'status'=>'active']);
        $cards = WhatnotChannel::create(['name'=>'Vortex Cards','status'=>'active']);
        $collects = WhatnotChannel::create(['name'=>'Vortex Collects','status'=>'active']);
        $wages = WeeklyPayoutBatch::create(['business_id'=>$business->id,'week_start'=>'2026-12-01','week_end'=>'2026-12-07','status'=>'draft','kind'=>'wages']);
        $run = WeeklyPayoutBatch::create(['business_id'=>$business->id,'week_start'=>'2026-12-01','week_end'=>'2026-12-31','status'=>'draft','kind'=>'tips']);
        foreach ([[$wages, $cards, 'hourly', 100, 0], [$run, $cards, 'show_tips', 25, 25], [$run, $collects, 'show_tips', 171, 171]] as [$batch,$channel,$type,$pay,$tips]) {
            (new Payout)->forceFill(['weekly_payout_batch_id'=>$batch->id,'streamer_id'=>$member->id,'payout_type'=>$type,
                'calculated_payout'=>$pay,'tips_included'=>$tips,'whatnot_channel_id'=>$channel->id,'status'=>'draft'])->save();
        }
        $run->recalculateTotal();
        $service = app(VcxPayRunReconciliation::class);
        $draft = $service->forRun($run);
        $this->assertEquals(25, $draft['projection']['groups']['Breaks + Cards']['recorded']);
        $this->assertEquals(25, $draft['projection']['groups']['Breaks + Cards']['tips']);
        $this->assertEquals(171, $draft['projection']['groups']['Other channels']['recorded']);
        $this->assertEquals(196, $draft['projection']['total']);
        $html = view('filament.resources.weekly-payout-batch-resource.pages.partials.vcx-pay-reconciliation',compact('run'))->render();
        $this->assertMatchesRegularExpression('/data-vx-pair-payout>\\$25\\.00</', $html);
        $this->assertStringNotContainsString('Hourly & shipping pay', $html);
        $this->assertStringNotContainsString('Marketplace earnings (payroll)', $html);
        $this->assertStringContainsString('Payroll details and full run reconciliation', $html);
        $this->assertStringContainsString('Vortex Collects', $html);
        $this->assertStringContainsString('Expected net payout', $html);
    }

}
