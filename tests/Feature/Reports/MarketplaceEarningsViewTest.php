<?php

namespace Tests\Feature\Reports;

use App\Models\Show;
use App\Models\WhatnotChannel;
use App\Models\WhatnotLedgerEntry;
use App\Models\WhatnotShowOrder;
use App\Services\MarketplaceEarnings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class MarketplaceEarningsViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_marketplace_earnings_template_is_valid_php_and_has_one_table(): void
    {
        $template = file_get_contents(resource_path('views/filament/pages/marketplace-reconciliation.blade.php'));
        $compiled = Blade::compileString($template);

        $this->assertNotEmpty(token_get_all($compiled, TOKEN_PARSE));
        $this->assertSame(1, substr_count($template, '</x-filament-panels::page>'));
        $this->assertSame(1, substr_count($template, 'No matching orders.'));
        $this->assertStringContainsString('colspan="12"', $template);
    }

    public function test_marketplace_earnings_come_from_completed_channel_ledger_and_not_a_show_order(): void
    {
        $channel = WhatnotChannel::create(['name' => 'Marketplace fixtures', 'status' => 'active']);
        $other = WhatnotChannel::create(['name' => 'Other fixture channel', 'status' => 'active']);
        $order = (object) ['id' => 1, 'whatnot_channel_id' => $channel->id, 'whatnot_order_id' => 'marketplace-fixture-order'];
        $service = app(MarketplaceEarnings::class);
        $this->assertSame('Waiting for ledger', $service->forOrders([$order])[1]['state']);

        foreach ([
            [$channel->id, 'Sales', 100, now()],
            [$channel->id, 'Commission fee', -12, now()],
            [$channel->id, 'Tips', 5, now()],
            [$channel->id, 'Refund', -7, now()],
            [$channel->id, 'Sales', 60, null],
            [$other->id, 'Sales', 40, now()],
        ] as [$channelId, $type, $amount, $completed]) {
            WhatnotLedgerEntry::create([
                'whatnot_channel_id' => $channelId,
                'whatnot_order_id' => $order->whatnot_order_id,
                'transaction_type' => $type,
                'amount' => $amount,
                'completed_date' => $completed,
            ]);
        }

        $result = $service->forOrders([$order]);
        $this->assertEqualsWithDelta(81, $result[1]['net'], 0.001);
        $this->assertEqualsWithDelta(5, $result[1]['tips'], 0.001);
        $this->assertEqualsWithDelta(-7, $result[1]['corrections'], 0.001);
        $this->assertSame($result, $service->forOrders([$order]));

        $show = Show::withoutEvents(fn () => Show::create([
            'whatnot_channel_id' => $channel->id,
            'title' => 'Show conflict fixture',
            'show_date' => today(),
            'status' => 'draft',
        ]));
        WhatnotShowOrder::create(['show_id' => $show->id, 'whatnot_order_id' => $order->whatnot_order_id]);
        $conflict = $service->forOrders([$order])[1];
        $this->assertSame('Show conflict', $conflict['state']);
        $this->assertNull($conflict['net']);
    }
}
