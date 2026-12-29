<?php

namespace Tests\Feature\Accounting;

use App\Models\Payout;
use App\Models\Setting;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use App\Support\InventoryRepurchaseTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryRepurchaseTransferEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private WeeklyPayoutBatch $run;
    private WhatnotChannel $channel;
    private Streamer $primary;
    private Streamer $partner;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $this->actingAs($owner);
        $this->run = WeeklyPayoutBatch::create([
            'week_start' => '2026-07-06', 'week_end' => '2026-07-12',
            'kind' => 'wages', 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $this->channel = WhatnotChannel::create(['name' => 'Synthetic channel', 'status' => 'active']);
        $this->primary = Streamer::create(['name' => 'Synthetic primary', 'status' => 'active']);
        $this->partner = Streamer::create(['name' => 'Synthetic partner', 'status' => 'active']);
        Setting::set(InventoryRepurchaseTransfer::IDS, json_encode([$this->primary->id, $this->partner->id]));
    }

    private function fixture(string $title, ?float $settled, string $reportStatus, float $reportCost): Show
    {
        $show = Show::withoutEvents(fn () => Show::create([
            'whatnot_channel_id' => $this->channel->id, 'title' => $title,
            'show_date' => '2026-07-09', 'status' => 'reconciled',
            'gross_revenue' => 800, 'completed_earnings' => $settled,
            'whatnot_net' => 0, 'analytics_sync_status' => null,
        ]));
        $show->streamers()->attach($this->primary->id, ['is_primary' => true]);
        $show->streamers()->attach($this->partner->id, ['is_primary' => false]);

        StreamerLogEntry::withoutEvents(fn () => StreamerLogEntry::create([
            'show_id' => $show->id, 'streamer_id' => $this->primary->id,
            'status' => $reportStatus, 'product_cost' => $reportCost,
        ]));
        foreach ([[$this->primary, 100], [$this->partner, 50]] as [$member, $amount]) {
            Payout::withoutEvents(fn () => Payout::create([
                'show_id' => $show->id, 'streamer_id' => $member->id,
                'weekly_payout_batch_id' => $this->run->id, 'payout_type' => 'profit_share',
                'status' => 'draft', 'product_cost' => 0, 'calculated_payout' => $amount,
            ]));
        }

        return $show;
    }

    public function test_partial_evidence_reports_missing_cost_and_earnings_separately_without_a_transfer(): void
    {
        $this->fixture('Cost gap', 600, 'pending', 120);
        $this->fixture('Cost and earnings gap', null, 'pending', 90);
        $result = InventoryRepurchaseTransfer::forRun($this->run);

        $this->assertSame(2, $result['expected_shows']);
        $this->assertSame(0, $result['shows']);
        $this->assertSame(1, $result['known_net']);
        $this->assertSame(0, $result['known_cost']);
        $this->assertSame(2, $result['known_pay']);
        $this->assertSame(600.0, $result['net']);
        $this->assertSame(300.0, $result['pay']);
        $this->assertNull($result['product_cost']);
        $this->assertNull($result['business_revenue']);
        $this->assertNull($result['transfer']);
        $this->assertContains('Cost gap — product cost not recorded in payroll or approved inventory.', $result['problems']);
        $this->assertContains('Cost and earnings gap — Whatnot net earnings not recorded; product cost not recorded in payroll or approved inventory.', $result['problems']);
    }

    public function test_approved_zero_cost_and_missing_draft_zero_are_distinct_without_rewriting_payroll(): void
    {
        $this->fixture('Documented no cost', 400, 'admin_approved', 0);
        $approved = $this->fixture('Approved cost', 600, 'admin_approved', 120);
        $payout = $this->run->payouts()->where('show_id', $approved->id)->where('streamer_id', $this->primary->id)->firstOrFail();
        $before = $payout->getRawOriginal();

        $result = InventoryRepurchaseTransfer::forRun($this->run);

        $this->assertSame(2, $result['known_cost']);
        $this->assertSame(2, $result['shows']);
        $this->assertSame(120.0, $result['product_cost']);
        $this->assertSame(580.0, $result['business_revenue']);
        $this->assertSame(700.0, $result['transfer']);
        $this->assertTrue($result['provisional']);
        $this->assertSame([], $result['problems']);
        $this->assertSame($before, $payout->fresh()->getRawOriginal());
    }

    public function test_closing_payroll_does_not_turn_an_unsupported_zero_into_recorded_cost(): void
    {
        $unconfirmed = $this->fixture('Historical placeholder', 600, 'pending', 120);
        $this->fixture('Approved zero', 400, 'admin_approved', 0);
        $payout = $this->run->payouts()->where('show_id', $unconfirmed->id)
            ->where('streamer_id', $this->primary->id)->firstOrFail();
        $payout->update(['calculation_notes' => 'No show report filed, so product cost counted as $0.00.']);
        $this->run->update(['status' => 'finalized']);
        $before = $payout->fresh()->getRawOriginal();

        $result = InventoryRepurchaseTransfer::forRun($this->run);

        $this->assertSame(1, $result['known_cost']);
        $this->assertSame(1, $result['shows']);
        $this->assertSame(0.0, $result['product_cost']);
        $this->assertNull($result['business_revenue']);
        $this->assertNull($result['transfer']);
        $this->assertContains('Historical placeholder — product cost not recorded in payroll or approved inventory.', $result['problems']);
        $this->assertSame($before, $payout->fresh()->getRawOriginal());
    }

    public function test_estimated_earnings_keep_the_transfer_provisional_after_payroll_closes(): void
    {
        $estimated = $this->fixture('Estimated earnings', null, 'admin_approved', 0);
        Show::withoutEvents(fn () => $estimated->update(['whatnot_net' => 600, 'analytics_sync_status' => 'complete']));
        // A settled zero takes precedence over a stale estimate.
        $settledZero = $this->fixture('Recorded zero', 0, 'admin_approved', 0);
        Show::withoutEvents(fn () => $settledZero->update(['whatnot_net' => 50]));
        $this->run->update(['status' => 'finalized']);
        $before = $this->run->payouts()->orderBy('id')->get()->map->getRawOriginal()->all();

        $result = InventoryRepurchaseTransfer::forRun($this->run);
        $this->assertSame([], $result['problems']);
        $this->assertSame(2, $result['known_net']);
        $this->assertSame(1, $result['estimated_net']);
        $this->assertSame(600.0, $result['net']);
        $this->assertSame(300.0, $result['transfer']);
        $this->assertTrue($result['provisional']);
        $this->assertFalse($result['compensation_provisional']);
        $markup = view('accounting.inventory-repurchase-transfer', ['repurchase' => $result])->render();
        $this->assertStringContainsString('Provisional', $markup);
        $this->assertStringContainsString('Earnings for 1 of 2 shows', $markup);
        $this->assertStringContainsString('Do not use these totals for a bank transfer', $markup);
        $this->assertStringNotContainsString('unfinalized compensation', $markup);

        Show::withoutEvents(fn () => $estimated->update(['completed_earnings' => 640]));
        $settled = InventoryRepurchaseTransfer::forRun($this->run);
        $this->assertFalse($settled['provisional']);
        $this->assertSame(0, $settled['estimated_net']);
        $this->assertSame(340.0, $settled['transfer']);
        $this->assertSame($before, $this->run->payouts()->orderBy('id')->get()->map->getRawOriginal()->all());
    }

    public function test_closed_zero_and_nonzero_approved_cost_are_flagged_as_conflicting(): void
    {
        $this->fixture('Conflicting evidence', 600, 'admin_approved', 120);
        $this->run->update(['status' => 'paid']);

        $result = InventoryRepurchaseTransfer::forRun($this->run);

        $this->assertSame(0, $result['known_cost']);
        $this->assertNull($result['transfer']);
        $this->assertContains('Conflicting evidence — closed payroll cost of zero conflicts with approved inventory cost.', $result['problems']);
    }


    public function test_workbook_example_subtracts_burden_once_not_positive_allowance_twice(): void
    {
        // Ty worksheet row 88: 12503.38 − 8064.50 − 250 − 66 − 216 − 165.
        $show = $this->fixture('Workbook row 88', 12503.38, 'admin_approved', 8064.50);
        $this->run->payouts()->where('show_id', $show->id)->where('streamer_id', $this->primary->id)
            ->update(['payout_type' => 'shift_share', 'product_cost' => 8064.50, 'burden_amount' => 250, 'calculated_payout' => 1122.56]);
        $this->run->payouts()->where('show_id', $show->id)->where('streamer_id', $this->partner->id)
            ->update(['calculated_payout' => 0]);
        Payout::withoutEvents(fn () => Payout::create([
            'show_id' => $show->id, 'streamer_id' => $this->primary->id,
            'weekly_payout_batch_id' => $this->run->id, 'payout_type' => 'show_hours',
            'status' => 'draft', 'calculated_payout' => 447,
        ]));
        Payout::withoutEvents(fn () => Payout::create([
            'streamer_id' => $this->primary->id, 'weekly_payout_batch_id' => $this->run->id,
            'payout_type' => 'weekly_burden_allowance', 'status' => 'draft', 'calculated_payout' => 250,
        ]));
        $totals = InventoryRepurchaseTransfer::forRun($this->run);

        $this->assertSame([], $totals['problems']);
        $this->assertSame(250.0, $totals['burden']);
        $this->assertSame(1569.56, $totals['pay']);
        $this->assertSame(2619.32, $totals['business_revenue']);
        $this->assertSame(10683.82, $totals['transfer']);
    }

    public function test_legacy_embedded_addback_is_not_silently_counted_twice(): void
    {
        $show = $this->fixture('Legacy allowance', 600, 'admin_approved', 120);
        $this->run->payouts()->where('show_id', $show->id)->where('streamer_id', $this->primary->id)
            ->update(['calculation_notes' => '[BURDEN_ADDBACK:123:2026-07] +$250 monthly burden add-back']);
        $totals = InventoryRepurchaseTransfer::forRun($this->run);
        $this->assertNull($totals['transfer']);
        $this->assertStringContainsString('legacy embedded burden allowance', implode(' ', $totals['problems']));
    }

    public function test_only_business_attributed_signed_ledger_adjustments_reduce_transfer(): void
    {
        $show = $this->fixture('Ledger show', 600, 'admin_approved', 120);
        DB::table('streamers')->where('id', $this->primary->id)->update(['ledger_charge_policy' => 'deduct']);
        DB::table('streamers')->where('id', $this->partner->id)->update(['ledger_charge_policy' => 'track']);
        foreach ([[-30, $this->partner, 'approved'], [10, $this->partner, 'approved'],
            [-15, $this->primary, 'approved'], [-99, $this->partner, 'pending']] as [$amount, $person, $status]) {
            $id = DB::table('whatnot_ledger_entries')->insertGetId([
                'whatnot_channel_id' => $this->channel->id, 'created_date' => now(), 'amount' => $amount,
                'transaction_type' => 'Shipping charge', 'status' => 'Completed',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('ledger_attributions')->insert([
                'whatnot_ledger_entry_id' => $id, 'category' => 'shipping', 'target' => 'show',
                'show_id' => $show->id, 'streamer_id' => $person->id, 'status' => $status,
                'reason' => 'test', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $totals = InventoryRepurchaseTransfer::forRun($this->run);
        $this->assertSame(20.0, $totals['ledger']);
        $this->assertSame(430.0, $totals['transfer']);
    }
}
