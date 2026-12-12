<?php

namespace Database\Seeders;

use App\Models\{Business, Streamer, WhatnotChannel, WeeklyPayoutBatch, Payout, PayRunLedgerCharge, WhatnotLedgerEntry};
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DevAcceptanceSeeder extends Seeder
{
    public function run(): void
    {
        if (parse_url(config('app.url'), PHP_URL_HOST) !== 'dev.vortexops.tech'
            || getenv('VORTEX_DEV_FIXTURES') !== 'YES'
            || ! preg_match('/dev|test|staging/i', DB::connection()->getDatabaseName())) {
            throw new \RuntimeException('Requires Dev URL, isolated Dev database name and VORTEX_DEV_FIXTURES=YES.');
        }

        DB::transaction(function () {
            $marker = 'DEV ACCEPTANCE v1';
            if (Streamer::where('email', 'acceptance-deduct@example.invalid')->exists()) {
                $this->command->warn('Acceptance fixtures already exist; leaving them unchanged.');
                return;
            }
            $business = Business::where('short_name', 'VCX')->firstOrFail();
            $fixtureBusiness = Business::create(['name' => $marker]);
            $member = fn ($key, $policy, $company) => Streamer::create([
                'name' => $marker.' '.$key, 'email' => 'acceptance-'.$key.'@example.invalid',
                'business_id' => $company->id, 'member_type' => 'streamer', 'streamer_type' => 'in_house',
                'status' => 'active', 'ledger_charge_policy' => $policy, 'payout_type' => 'shift_share',
                'payout_percentage' => 10, 'compensation_override_fields' => [],
            ]);
            $deduct = $member('deduct', 'deduct', $fixtureBusiness);
            $track = $member('track', 'track', $fixtureBusiness);
            $collects = $member('collects', 'track', $business);
            $breaks = WhatnotChannel::create(['name' => $marker.' Breaks', 'status' => 'active']);
            $cards = WhatnotChannel::create(['name' => $marker.' Cards', 'status' => 'active']);
            // Find a complete unused week for both businesses, including legacy all-business runs.
            $date = now()->startOfWeek()->subDay();
            for ($attempt = 0; $attempt < 520; $attempt++, $date->subWeek()) {
                $start = $date->copy()->subDays(6)->toDateString();
                $end = $date->toDateString();
                if (! WeeklyPayoutBatch::overlapping($start, $end, businessId: $fixtureBusiness->id)
                    && ! WeeklyPayoutBatch::overlapping($start, $end, businessId: $business->id)) {
                    break;
                }
            }
            if ($attempt === 520) {
                throw new \RuntimeException('No unused acceptance payroll week found in the last ten years.');
            }
            $run = WeeklyPayoutBatch::create(['business_id' => $fixtureBusiness->id, 'week_start' => $start,
                'week_end' => $end, 'status' => 'draft', 'notes' => $marker]);
            Payout::create(['streamer_id' => $deduct->id, 'weekly_payout_batch_id' => $run->id,
                'payout_type' => 'shift_share', 'calculated_payout' => 100, 'gross_show_revenue' => 500,
                'owner_fee_deducted' => 0, 'tips_included' => 0, 'status' => 'draft']);
            $run->recalculateTotal();
            foreach ([['outstanding', -20, $deduct, null], ['pending', -30, $deduct, 'pending'],
                ['waived', -15, $deduct, 'removed'], ['carried', -25, $deduct, 'carried'],
                ['track', -50, $track, null]] as [$key, $amount, $streamer, $status]) {
                $entry = DB::table('whatnot_ledger_entries')->insertGetId([
                    'whatnot_channel_id' => $breaks->id, 'created_date' => $date,
                    'amount' => $amount, 'transaction_type' => 'Shipping charge',
                    'whatnot_order_id' => 'dev-acceptance-ledger-'.$key, 'message' => $marker,
                    'status' => 'Completed', 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('ledger_attributions')->insert([
                    'whatnot_ledger_entry_id' => $entry, 'category' => 'shipping', 'target' => 'streamer',
                    'streamer_id' => $streamer->id, 'business_id' => $streamer->business_id,
                    'status' => 'approved', 'reason' => $marker, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($status) {
                    PayRunLedgerCharge::create(['weekly_payout_batch_id' => $run->id, 'streamer_id' => $streamer->id,
                        'whatnot_ledger_entry_id' => $entry, 'category' => 'shipping', 'ledger_amount' => $amount,
                        'amount' => abs($amount), 'deducted_amount' => 0, 'status' => $status,
                        'edited' => $status === 'removed', 'reason' => $marker]);
                }
            }
            foreach (['assigned', 'unassigned', 'waiting'] as $key) {
                $order = 'dev-acceptance-market-'.$key;
                DB::table('marketplace_orders')->insert([
                    'whatnot_channel_id' => $cards->id, 'whatnot_order_id' => $order,
                    'snapshot_id' => 1, 'status' => 'completed', 'ordered_at' => $date,
                    'subtotal' => 100, 'item_name' => $marker.' '.$key,
                    'streamer_id' => $key === 'assigned' ? $collects->id : null,
                    'assignment_note' => $key === 'assigned' ? $marker : null,
                    'assigned_at' => $key === 'assigned' ? now() : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($key !== 'waiting') {
                    foreach (['Sales' => 100, 'Commission fee' => -12, 'Tips' => 5, 'Refund' => -7] as $type => $amount) {
                        WhatnotLedgerEntry::create(['whatnot_channel_id' => $cards->id, 'whatnot_order_id' => $order,
                            'transaction_type' => $type, 'amount' => $amount, 'created_date' => $date, 'completed_date' => $date]);
                    }
                }
            }
            // Use an existing draft only if it is our own fixture; never attach to real payroll.
            $cross = WeeklyPayoutBatch::create(['business_id' => $business->id, 'week_start' => $start,
                'week_end' => $end, 'status' => 'draft', 'notes' => $marker.' cross-channel']);
            foreach ([[$breaks, 100, 0], [$cards, 150, 25]] as [$channel, $pay, $tips]) {
                Payout::create(['streamer_id' => $collects->id, 'weekly_payout_batch_id' => $cross->id,
                    'whatnot_channel_id' => $channel->id, 'payout_type' => 'shift_share',
                    'calculated_payout' => $pay + $tips, 'gross_show_revenue' => 500,
                    'owner_fee_deducted' => 0, 'tips_included' => $tips, 'status' => 'draft']);
            }
            $cross->recalculateTotal();
            $loan = $deduct->loans()->create(['label' => $marker.' advance', 'original_amount' => 100,
                'weekly_repayment' => 10, 'remaining_balance' => 100, 'status' => 'active']);
            $loan->recordManualPayment(25, $end);
            $this->command->info("Acceptance dates: {$start} through {$end}; cross-channel draft total 275; loan balance 75.");
        });
    }
}
