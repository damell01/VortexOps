<?php

namespace Tests\Feature\Businesses;

use App\Models\Business;
use App\Models\Payout;
use App\Models\Setting;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WhatnotChannel;
use App\Services\PayRunAutomationService;
use App\Services\PayoutService;
use App\Services\SharedWeeklyBurden;
use App\Support\InventoryRepurchaseTransfer;
use App\Support\PaymentStructure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SharedWeeklyBurdenTest extends TestCase
{
    use RefreshDatabase;

    public function test_combined_draft_regeneration_uses_workbook_formula_and_separate_allowance(): void
    {
        $this->exercise(null);
    }

    public function test_separate_wages_and_share_runs_reuse_one_claim_and_allowance(): void
    {
        $this->exercise('wages');
    }

    private function exercise(?string $kind): void
    {
        $this->travelTo(now()->setDate(2026, 8, 10));
        $owner = User::factory()->create(['email' => 'dbellcreations@gmail.com']);
        $this->actingAs($owner);
        $business = Business::where('short_name', 'VCX')->firstOrFail();
        $channelA = WhatnotChannel::create(['name' => 'Weekly Breaks', 'status' => 'active']);
        $channelB = WhatnotChannel::create(['name' => 'Weekly Cards', 'status' => 'active']);
        Setting::set('payroll_week_start_day', '3');
        Setting::set('default_owner_fee_type', 'percentage');
        Setting::set('default_owner_fee_value', '3.5');
        Setting::set('default_owner_fee_deduct_from_payout', '1');

        $members = [];
        foreach (['Arrangement A', 'Arrangement B', 'Unrelated'] as $name) {
            $member = Streamer::create([
                'name' => $name, 'member_type' => 'streamer', 'streamer_type' => 'in_house', 'status' => 'active',
                'business_id' => $business->id, 'compensation_override_fields' => [],
            ]);
            PaymentStructure::saveOverrides($member, [
                'payout_type' => 'shift_share', 'hourly_rate' => 22, 'pwe_rate' => 1, 'label_rate' => 1.5,
                'payout_percentage' => 30, 'burden_rate_type' => 'flat', 'burden_rate_value' => 50, 'include_tips' => false,
            ]);
            $members[] = $member->fresh();
        }
        [$a, $b, $unrelated] = $members;
        Setting::set(InventoryRepurchaseTransfer::IDS, json_encode([$a->id, $b->id]));
        Setting::set('payroll_addback_streamer_'.$a->id, json_encode([
            'enabled' => true, 'weekly_effective_from' => '2026-06-24', 'amount' => 250,
            'monthly_cap' => 1000, 'max_per_month' => 4, 'payday_offset_days' => 2,
        ]));
        $make = function (Streamer $member, WhatnotChannel $channel, string $date) use ($owner): Show {
            $show = Show::create([
                'whatnot_channel_id' => $channel->id, 'title' => 'Weekly show '.$date.' '.$member->name,
                'show_date' => $date, 'gross_revenue' => 14323, 'whatnot_net' => 12000,
                'completed_earnings' => 12503.38, 'tips' => 0, 'status' => 'reconciled',
                'created_by' => $owner->id,
            ]);
            $show->streamers()->attach($member->id, ['is_primary' => true]);
            StreamerLogEntry::create([
                'show_id' => $show->id, 'streamer_id' => $member->id, 'status' => 'admin_approved',
                'hours_streamed' => 7.5, 'product_cost' => 8064.50,
                'pwe_count' => 66, 'label_count' => 144, 'number_of_shipments' => 210,
            ]);
            return $show;
        };
        $first = $make($a, $channelA, '2026-06-24');
        $second = $make($b, $channelB, '2026-06-25');
        $regular = $make($unrelated, $channelB, '2026-06-25');
        foreach (['2026-07-01','2026-07-08','2026-07-15','2026-07-22','2026-07-29'] as $date) {
            $make($b, $channelB, $date);
        }
        $sync = app(PayRunAutomationService::class);
        $batch = $sync->syncWeek('2026-06-24', true, $business->id, $kind)['batch'];
        $share = fn ($show) => Payout::where('show_id', $show->id)->where('payout_type', 'shift_share')->firstOrFail();
        $allowance = fn ($run) => $run->payouts()->where('payout_type', SharedWeeklyBurden::ALLOWANCE);
        // Workbook Ty!P88/O88 exactly: 12503.38 - 8064.50 - 250 - 66 - 216 - 165; 30%.
        $this->assertEqualsWithDelta(3741.88, (float) $share($first)->net_revenue_basis, .001);
        $this->assertEqualsWithDelta(1122.56, (float) $share($first)->calculated_payout, .001);
        $this->assertEqualsWithDelta(250, (float) $share($first)->burden_amount, .001);
        $this->assertEqualsWithDelta(0, (float) $share($first)->owner_fee_deducted, .001);
        $this->assertGreaterThan(0, (float) $share($regular)->owner_fee_deducted);
        $this->assertEqualsWithDelta(0, (float) $share($second)->burden_amount, .001);
        $this->assertEqualsWithDelta(50, (float) $share($regular)->burden_amount, .001);
        $this->assertCount(1, $allowance($batch)->get());
        $this->assertEqualsWithDelta(250, (float) $allowance($batch)->firstOrFail()->calculated_payout, .001);
        $firstAllowanceId = $allowance($batch)->firstOrFail()->id;
        $totalBefore = (float) $batch->total_payout;
        $repeat = $sync->syncWeek('2026-06-24', true, $business->id, $kind)['batch'];
        $this->assertSame($firstAllowanceId, $allowance($repeat)->firstOrFail()->id);
        $this->assertEqualsWithDelta($totalBefore, (float) $repeat->total_payout, .001);
        foreach (['2026-07-01','2026-07-08','2026-07-15','2026-07-22','2026-07-29'] as $date) {
            $sync->syncWeek($date, true, $business->id, $kind);
        }
        $this->assertSame(4, DB::table('shared_weekly_burdens')->whereBetween('payday',['2026-07-01','2026-07-31'])->where('amount_cents','>',0)->count());
        $this->assertSame(100000, (int) DB::table('shared_weekly_burdens')->whereBetween('payday',['2026-07-01','2026-07-31'])->sum('amount_cents'));
        $this->assertSame(1, DB::table('shared_weekly_burdens')->where('payday','2026-08-06')->where('amount_cents','>',0)->count());
        $this->assertSame(1, DB::table('shared_weekly_burdens')->where('payday','2026-07-30')->where('amount_cents',0)->count());
        $this->assertSame(0, app(SharedWeeklyBurden::class)->summary($repeat)['remaining_cents']);
        // Validate through the same transaction gate used by finalization.
        DB::transaction(fn () => app(SharedWeeklyBurden::class)->validate($repeat));
        if ($kind === 'wages') {
            $shareRun = $sync->syncWeek('2026-06-24', true, $business->id, 'share')['batch'];
            $this->assertSame(0, $allowance($shareRun)->count());
            try {
                DB::transaction(fn () => app(SharedWeeklyBurden::class)->validate($shareRun));
                $this->fail('A share run must wait for the wage settlement.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Finalize the shared arrangement', $e->getMessage());
            }
            app(PayoutService::class)->finalizeBatch($repeat->fresh(), true);
            $this->assertSame('finalized', $repeat->fresh()->status);
            app(PayoutService::class)->undoFinalization($repeat->fresh(), 'Regression: reopen wages');
            $this->assertSame('draft', $repeat->fresh()->status);
            $this->assertSame($firstAllowanceId, $allowance($repeat)->firstOrFail()->id);
            app(PayoutService::class)->finalizeBatch($repeat->fresh(), true);
            app(PayoutService::class)->finalizeBatch($shareRun->fresh(), true);
            $this->assertSame('finalized', $shareRun->fresh()->status);
            $this->assertSame(0, $allowance($shareRun)->count());
            return;
        }
        $allowance($repeat)->firstOrFail()->update(['calculated_payout' => 251]);
        $this->expectExceptionMessage('Weekly burden charge and allowance do not reconcile');
        DB::transaction(fn () => app(SharedWeeklyBurden::class)->validate($repeat));
    }
}
