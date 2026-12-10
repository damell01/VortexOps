<?php

namespace Tests\Support;

use App\Models\Business;
use App\Models\Payout;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use Illuminate\Support\Facades\DB;

final class CrossChannelPayoutFixture
{
    public const FROM = '2026-11-24';
    public const UNTIL = '2026-11-30';

    public const TOTALS = [
        'net_paid_cents' => 16925, 'tips_in_paid_lines_cents' => 1425, 'deductions_in_paid_lines_cents' => 250,
        'tips_in_unpaid_lines_cents' => 1500, 'approved_ledger_tips_cents' => 700, 'approved_ledger_corrections_cents' => -175,
    ];

    /** @return array{business_id: int, channel_ids: list<int>} */
    public static function seed(): array
    {
        config(['vortex.whatnot.timezone' => 'America/Chicago']);
        $collects = Business::where('short_name', 'VCX')->sole();
        $other = Business::where('short_name', 'Estill')->sole();
        $channel = fn ($name) => WhatnotChannel::create(['name' => $name, 'status' => 'active']);
        $breaks = $channel('Sample Breaks cross-channel');
        $cards = $channel('Sample Cards cross-channel');
        $excluded = $channel('Unselected cross-channel');
        $member = fn ($name, $company) => Streamer::create([
            'name' => $name, 'business_id' => $company->id, 'member_type' => 'streamer',
            'streamer_type' => 'in_house', 'payout_type' => 'flat_rate', 'status' => 'active',
        ]);
        $collectsStreamer = $member('Same worker across channels', $collects);
        $outsider = $member('Different business on the same show', $other);
        $paidBatch = WeeklyPayoutBatch::create([
            'business_id' => $collects->id, 'status' => 'paid',
            'week_start' => self::FROM, 'week_end' => self::UNTIL,
        ]);
        $show = fn ($channel, $date, $time, $id) => Show::withoutEvents(fn () => Show::create([
            'whatnot_channel_id' => $channel->id, 'title' => 'Cross-channel show '.$id, 'show_date' => $date,
            'whatnot_show_id' => $id, 'start_time' => $time, 'status' => 'draft',
        ]));
        $bShow = $show($breaks, '2026-11-23', '20:00:00', 'cross-b');
        $cShow = $show($cards, '2026-11-30', '15:00:00', 'cross-c');
        $late = $show($cards, '2026-11-30', '20:00:00', 'cross-after');
        $elsewhere = $show($excluded, '2026-11-27', '09:00:00', 'cross-unselected');

        $payout = fn ($show, $person, $pay, $tips, $deduction = 0, $type = 'flat_rate', $status = 'paid', $batchId = null) => Payout::create([
            'show_id' => $show->id, 'streamer_id' => $person->id, 'weekly_payout_batch_id' => $batchId,
            'payout_type' => $type, 'status' => $status, 'gross_show_revenue' => 0,
            'calculated_payout' => $pay, 'tips_included' => $tips, 'ledger_charges_deducted' => $deduction,
        ]);
        $payout($bShow, $collectsStreamer, '100.25', '5.25', '2.50', batchId: $paidBatch->id);
        $payout($cShow, $collectsStreamer, '60.00', 0);
        $payout($cShow, $collectsStreamer, '9.00', '9.00', type: 'show_tips');
        $payout($bShow, $outsider, '70.00', '4.00');
        $payout($late, $collectsStreamer, '50.00', '5.00');
        $payout($elsewhere, $collectsStreamer, '80.00', '1.00');
        $payout($bShow, $collectsStreamer, '15.00', '15.00', type: 'show_tips', status: 'draft');

        $ledger = function ($show, $channel, $streamer, $type, $amount, $status = 'approved', $completed = true) {
            $id = DB::table('whatnot_ledger_entries')->insertGetId([
                'whatnot_channel_id' => $channel->id, 'amount' => $amount, 'transaction_type' => $type,
                'created_date' => '2026-11-24 02:01:00', 'completed_date' => $completed ? '2026-11-24 03:00:00' : null,
            ]);
            DB::table('ledger_attributions')->insert([
                'whatnot_ledger_entry_id' => $id, 'show_id' => $show->id, 'streamer_id' => $streamer?->id,
                'business_id' => $streamer?->business_id, 'category' => $type, 'target' => 'show',
                'status' => $status, 'reason' => 'Synthetic report case',
            ]);
        };
        $ledger($bShow, $breaks, $collectsStreamer, 'tips', 7);
        $ledger($bShow, $breaks, $collectsStreamer, 'refunds', -3);
        $ledger($bShow, $breaks, $collectsStreamer, 'correction', 1.25);
        $ledger($bShow, $cards, $collectsStreamer, 'tips', 20);
        $ledger($bShow, $breaks, $outsider, 'tips', 50);
        $ledger($cShow, $cards, $collectsStreamer, 'tips', 12, 'pending');
        $ledger($cShow, $cards, $collectsStreamer, 'tips', 13, completed: false);
        $ledger($cShow, $cards, null, 'tips', 14);

        return ['business_id' => $collects->id, 'channel_ids' => [$breaks->id, $cards->id]];
    }
}
