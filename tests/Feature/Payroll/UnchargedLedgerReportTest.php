<?php

namespace Tests\Feature\Payroll;

use App\Livewire\LedgerCharges;
use App\Models\Business;
use App\Models\PayRunLedgerCharge;
use App\Models\Streamer;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use App\Services\LedgerChargeReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class UnchargedLedgerReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_uncharged_filter_keeps_unsatisfied_lines_and_scopes_streamers_and_csv(): void
    {
        $this->actingAs(User::factory()->create());
        $business = Business::where('short_name', 'Estill')->firstOrFail();
        $other = Business::where('short_name', 'VCX')->firstOrFail();
        $channel = WhatnotChannel::create(['name' => 'Uncharged audit fixture', 'status' => 'active']);
        $makeStreamer = fn ($name, $businessId, $policy) => tap(Streamer::create([
            'name' => $name, 'business_id' => $businessId,
            'member_type' => 'streamer', 'streamer_type' => 'in_house', 'status' => 'active',
            'payout_type' => 'flat_rate',
        ]), fn (Streamer $streamer) => $streamer->forceFill(['ledger_charge_policy' => $policy])->save());
        $regular = $makeStreamer('Default fixture streamer', $business->id, 'default');
        $tracking = $makeStreamer('Track-only fixture streamer', $other->id, 'track');
        $draft = WeeklyPayoutBatch::create([
            'business_id' => $business->id, 'status' => 'draft',
            'week_start' => '2026-06-08', 'week_end' => '2026-06-14',
        ]);
        $closed = WeeklyPayoutBatch::create([
            'business_id' => $business->id, 'status' => 'paid',
            'week_start' => '2026-06-01', 'week_end' => '2026-06-07',
        ]);

        $entry = function (Streamer $person, string $label, int $amount) use ($channel): int {
            $id = DB::table('whatnot_ledger_entries')->insertGetId([
                'whatnot_channel_id' => $channel->id, 'created_date' => '2026-06-04 13:00:00',
                'transaction_type' => 'Shipping charge', 'amount' => -$amount,
                'whatnot_order_id' => $label, 'message' => $label,
            ]);
            DB::table('ledger_attributions')->insert([
                'whatnot_ledger_entry_id' => $id, 'category' => 'shipping', 'target' => 'streamer',
                'streamer_id' => $person->id, 'business_id' => $person->business_id, 'status' => 'approved', 'reason' => 'Synthetic fixture',
            ]);

            return $id;
        };
        $stamp = fn (int $id, WeeklyPayoutBatch $batch, string $status, int $amount) => PayRunLedgerCharge::create([
            'weekly_payout_batch_id' => $batch->id, 'streamer_id' => $regular->id,
            'whatnot_ledger_entry_id' => $id, 'category' => 'shipping',
            'ledger_amount' => -$amount, 'amount' => $amount,
            'status' => $status, 'deducted_amount' => $status === 'deducted' ? $amount : 0,
        ]);

        $paid = $entry($regular, 'fixture-already-withheld', 10);
        $stamp($paid, $closed, 'deducted', 10);
        $stamp($paid, $draft, 'removed', 10);
        $stamp($entry($regular, 'fixture-waiting-draft', 15), $draft, 'pending', 15);
        $stamp($entry($regular, 'fixture-carried-forward', 20), $closed, 'carried', 20);
        $stamp($entry($regular, 'fixture-removed-from-run', 25), $draft, 'removed', 25);
        $entry($tracking, 'fixture-tracking-without-pay', 30);

        $report = app(LedgerChargeReport::class);
        $allRows = $report->lines('2026-06-01', '2026-06-14', null, null, 1, 20);
        $this->assertSame('deducted', $allRows->firstWhere('id', $paid)->pay_status);
        $this->assertSame(5, $report->count('2026-06-01', '2026-06-14', null, null));
        $this->assertSame(4, $report->count('2026-06-01', '2026-06-14', null, null, true));
        $summary = $report->summary('2026-06-01', '2026-06-14', unchargedOnly: true);
        $this->assertSame(4, $summary['entries']);
        $this->assertEqualsWithDelta(-90, $summary['totals']['total'], 0.001);

        $view = Livewire::test(LedgerCharges::class)
            ->set('period', 'custom')->set('from', '2026-06-01')->set('until', '2026-06-14')
            ->assertSee('fixture-already-withheld')->set('unchargedOnly', true)
            ->assertDontSee('fixture-already-withheld')->assertSee('fixture-waiting-draft')
            ->assertSee('fixture-carried-forward')->assertSee('fixture-removed-from-run')
            ->assertSee('fixture-tracking-without-pay')->assertSee('Track only');
        $view->call('export')->assertFileDownloaded('ledger-charges_20260601-20260614.csv');
        $csv = base64_decode($view->effects['download']['content'], true);
        $this->assertStringContainsString('fixture-tracking-without-pay', $csv);
        $this->assertStringNotContainsString('fixture-already-withheld', $csv);

        Livewire::test(LedgerCharges::class, ['lockedStreamerId' => $tracking->id])
            ->set('period', 'custom')->set('from', '2026-06-01')->set('until', '2026-06-14')
            ->set('streamer', $regular->id)->set('unchargedOnly', true)
            ->assertSee('fixture-tracking-without-pay')->assertDontSee('fixture-waiting-draft');
        $this->assertDatabaseCount('pay_run_ledger_charges', 5);
        $this->assertDatabaseCount('payouts', 0);
    }
}
