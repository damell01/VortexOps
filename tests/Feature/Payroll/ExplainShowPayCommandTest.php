<?php

namespace Tests\Feature\Payroll;

use App\Models\Shipment;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\WhatnotChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** payroll:explain-show says why a show pays what it pays and changes nothing. */
class ExplainShowPayCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_names_the_shipment_that_blocks_the_envelope_and_package_split(): void
    {
        $channel = WhatnotChannel::create(['name' => 'Vortex Breaks', 'status' => 'active']);
        $show = Show::create(['whatnot_channel_id' => $channel->id, 'title' => 'Giveaway night', 'show_date' => now()->toDateString(),
            'status' => 'reconciled', 'gross_revenue' => 100, 'whatnot_net' => 80, 'is_operational' => true]);
        $ty = Streamer::create(['name' => 'Ty', 'status' => 'active', 'payout_type' => 'pwe_labels', 'pwe_rate' => 1, 'label_rate' => 2]);
        $show->streamers()->attach($ty->id, ['is_primary' => true]);
        StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $ty->id, 'status' => 'admin_approved', 'product_cost' => 30]);
        foreach ([['A1', 'Ground Advantage'], ['A2', 'Plain White Envelope'], ['A3', 'USPS Mystery Service']] as [$id, $service]) {
            Shipment::create(['show_id' => $show->id, 'buyer_username' => 'b'.$id, 'item_count' => 1, 'status' => 'label_created',
                'raw_payload' => ['shipment_id' => $id, 'shipping_service' => $service]]);
        }
        $before = [Shipment::count(), \App\Models\Payout::count(), StreamerLogEntry::first()->updated_at?->toDateTimeString()];

        $this->artisan('payroll:explain-show', ['show' => $show->id])
            ->expectsOutputToContain('Split from Whatnot: NOT available')
            ->expectsOutputToContain('Ty (primary)')
            ->expectsOutputToContain('Saved pay lines: none')
            ->expectsOutputToContain('Nothing was changed.')
            ->assertSuccessful();

        $this->assertSame($before, [Shipment::count(), \App\Models\Payout::count(), StreamerLogEntry::first()->updated_at?->toDateTimeString()]);
    }
}
