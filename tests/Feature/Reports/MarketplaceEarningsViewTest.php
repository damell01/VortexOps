<?php

namespace Tests\Feature\Reports;

use App\Filament\Pages\MarketplaceReconciliation;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\User;
use App\Models\WhatnotChannel;
use App\Models\WhatnotLedgerEntry;
use App\Models\WhatnotShowOrder;
use App\Services\MarketplaceEarnings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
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

    public function test_marketplace_can_attribute_an_order_once_and_restore_it_to_the_unassigned_queue(): void
    {
        $owner = User::factory()->create(['email' => 'dbellcreations@gmail.com']);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $channel = WhatnotChannel::create(['name' => 'Marketplace UI fixture', 'status' => 'active']);
        $streamer = Streamer::create([
            'name' => 'Marketplace fixture streamer', 'member_type' => 'streamer',
            'status' => 'active', 'streamer_type' => 'in_house', 'payout_type' => 'flat_rate',
        ]);
        $orderId = DB::table('marketplace_orders')->insertGetId([
            'whatnot_channel_id' => $channel->id, 'whatnot_order_id' => 'fixture-marketplace-ui',
            'snapshot_id' => 1, 'item_name' => 'Sample marketplace item',
            'status' => 'completed', 'subtotal' => '50.00', 'ordered_at' => now(),
        ]);

        $page = Livewire::test(MarketplaceReconciliation::class)
            ->assertSee('Sample marketplace item')->assertSee('Waiting for ledger')
            ->call('selectOrder', $orderId)->assertSee('Save assignment')
            ->set('streamerId', $streamer->id)->set('reason', 'Identified on synthetic item')
            ->call('assign')->assertHasNoErrors()->assertSee('No matching orders.')
            ->set('filter', 'assigned')->assertSee('Marketplace fixture streamer');

        $this->assertDatabaseHas('marketplace_orders', [
            'id' => $orderId, 'streamer_id' => $streamer->id, 'assigned_by' => $owner->id,
        ]);
        $this->assertDatabaseHas('marketplace_assignment_history', [
            'marketplace_order_id' => $orderId, 'previous_streamer_id' => null,
            'streamer_id' => $streamer->id, 'actor_id' => $owner->id,
        ]);

        $page->call('selectOrder', $orderId)->set('reason', 'Replay the same attribution')
            ->call('assign')->assertHasNoErrors();
        $this->assertDatabaseCount('marketplace_assignment_history', 1);

        $page->call('selectOrder', $orderId)->set('streamerId', null)->set('reason', 'Undo synthetic attribution')
            ->call('assign')->assertHasNoErrors()->assertSee('No matching orders.')
            ->set('filter', 'unassigned')->assertSee('Sample marketplace item');

        $this->assertDatabaseHas('marketplace_orders', ['id' => $orderId, 'streamer_id' => null]);
        $this->assertDatabaseHas('marketplace_assignment_history', [
            'marketplace_order_id' => $orderId, 'previous_streamer_id' => $streamer->id,
            'streamer_id' => null, 'actor_id' => $owner->id,
        ]);
        $this->assertDatabaseCount('marketplace_assignment_history', 2);
        $this->assertDatabaseCount('payouts', 0);
    }

    public function test_marketplace_page_rejects_a_user_without_finance_admin_access(): void
    {
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(MarketplaceReconciliation::class)->assertForbidden();
        $this->assertDatabaseCount('marketplace_assignment_history', 0);
    }
}
