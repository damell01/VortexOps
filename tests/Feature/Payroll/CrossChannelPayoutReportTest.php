<?php

namespace Tests\Feature\Payroll;

use App\Services\CrossChannelPayoutReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CrossChannelPayoutFixture;
use Tests\TestCase;

class CrossChannelPayoutReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_cross_channel_totals_keep_ledger_evidence_separate_and_respect_the_utc_show_period(): void
    {
        ['business_id' => $businessId, 'channel_ids' => $channelIds] = CrossChannelPayoutFixture::seed();
        $result = app(CrossChannelPayoutReport::class)->between($businessId, $channelIds, CrossChannelPayoutFixture::FROM, CrossChannelPayoutFixture::UNTIL);
        $this->assertCount(2, $result['rows']);
        $this->assertSame([10025, 6900], array_column($result['rows'], 'net_paid_cents'));
        $this->assertSame([525, 900], array_column($result['rows'], 'tips_in_paid_lines_cents'));
        $this->assertSame([700, 0], array_column($result['rows'], 'approved_ledger_tips_cents'));
        $this->assertSame(CrossChannelPayoutFixture::TOTALS, $result['totals']);
        $this->artisan('report:cross-channel-payouts', [
            'business' => (string) $businessId, 'from' => CrossChannelPayoutFixture::FROM, 'until' => CrossChannelPayoutFixture::UNTIL, '--channel' => $channelIds,
        ])->expectsOutputToContain('Recorded paid lines only')->expectsOutputToContain('169.25')->assertSuccessful();
        $this->assertDatabaseCount('payouts', 7);
        $this->assertDatabaseCount('ledger_attributions', 8);
    }
}
