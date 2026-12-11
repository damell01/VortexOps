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
use App\Services\MarketplaceOwnership;
use App\Support\ChannelContext;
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
        $this->assertStringContainsString('colspan="13"', $template);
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
            [$channel->id, 'Payout transfer', -200, now()],
            [$channel->id, 'Unclassified event', 500, now()],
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
        $this->assertSame('No listing ID on matched ledger activity', $result[1]['ownership_evidence']);
        $this->assertEqualsWithDelta(5, $result[1]['tips'], 0.001);
        $this->assertEqualsWithDelta(-7, $result[1]['corrections'], 0.001);
        $this->assertSame($result, $service->forOrders([$order]));

        $entry = WhatnotLedgerEntry::where('whatnot_channel_id', $channel->id)->where('transaction_type', 'Refund')->firstOrFail();
        DB::table('ledger_attributions')->insert([
            'whatnot_ledger_entry_id' => $entry->id, 'category' => 'refunds',
            'target' => 'streamer', 'status' => 'approved', 'reason' => 'Already reconciled',
        ]);
        $conflict = $service->forOrders([$order])[1];
        $this->assertSame('Ledger attribution conflict', $conflict['state']);
        $this->assertNull($conflict['net']);
        $this->assertNull($conflict['ownership_evidence']);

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
        $this->assertNull($conflict['ownership_evidence']);
    }

    public function test_marketplace_earnings_batch_keeps_order_ids_separate_by_channel(): void
    {
        $channel = WhatnotChannel::create(['name' => 'First Marketplace', 'status' => 'active']);
        $other = WhatnotChannel::create(['name' => 'Second Marketplace', 'status' => 'active']);
        $order = (object) ['id' => 1, 'whatnot_channel_id' => $channel->id, 'whatnot_order_id' => 'shared-id'];
        foreach ([[$channel->id, 81], [$other->id, 40]] as [$channelId, $amount]) {
            WhatnotLedgerEntry::create([
                'whatnot_channel_id' => $channelId, 'whatnot_order_id' => $order->whatnot_order_id,
                'transaction_type' => 'Sales', 'amount' => $amount, 'completed_date' => now(),
            ]);
        }
        $service = app(MarketplaceEarnings::class);

        $sameChannel = array_map(fn ($id) => (object) [
            'id' => $id, 'whatnot_channel_id' => $channel->id, 'whatnot_order_id' => 'other-order-'.$id,
        ], range(2, 24));
        $otherChannel = (object) ['id' => 25, 'whatnot_channel_id' => $other->id, 'whatnot_order_id' => $order->whatnot_order_id];
        $this->expectsDatabaseQueryCount(3);
        $batch = $service->forOrders([$order, ...$sameChannel, $otherChannel]);
        $this->assertEquals(81, $batch[1]['net']);
        $this->assertSame('Waiting for ledger', $batch[24]['state']);
        $this->assertEquals(40, $batch[25]['net']);
    }

    public function test_verified_listing_assigns_only_unreviewed_orders_on_the_same_channel(): void
    {
        $owner = User::factory()->create(['email' => 'dbellcreations@gmail.com']);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $channel = WhatnotChannel::create(['name' => 'Verified listings', 'status' => 'active']);
        $other = WhatnotChannel::create(['name' => 'Other listings', 'status' => 'active']);
        $streamer = Streamer::create([
            'name' => 'Verified seller', 'member_type' => 'streamer', 'status' => 'active',
            'streamer_type' => 'in_house', 'payout_type' => 'flat_rate',
        ]);

        $order = function (int $channelId, string $id, array $listings): int {
            $orderId = DB::table('marketplace_orders')->insertGetId([
                'whatnot_channel_id' => $channelId, 'whatnot_order_id' => $id,
                'snapshot_id' => 1, 'status' => 'completed',
            ]);
            foreach ($listings as $listing) {
                WhatnotLedgerEntry::create([
                    'whatnot_channel_id' => $channelId, 'whatnot_order_id' => $id,
                    'listing_id' => $listing, 'transaction_type' => 'Sales',
                    'amount' => 40, 'completed_date' => now(),
                ]);
            }
            return $orderId;
        };

        $verified = $order($channel->id, 'verified', ['listing-1']);
        Livewire::test(MarketplaceReconciliation::class)
            ->call('selectOrder', $verified)->set('streamerId', $streamer->id)
            ->set('reason', 'Ownership confirmed by seller')->set('rememberListing', true)
            ->call('assign')->assertHasNoErrors();

        $eligible = $order($channel->id, 'eligible', ['listing-1']);
        $ambiguous = $order($channel->id, 'ambiguous', ['listing-1', 'listing-2']);
        $unidentified = $order($channel->id, 'missing', ['listing-1', null]);
        $foreign = $order($other->id, 'foreign', ['listing-1']);
        $manual = $order($channel->id, 'reviewed', ['listing-1']);
        DB::table('marketplace_assignment_history')->insert([
            'marketplace_order_id' => $manual, 'previous_streamer_id' => $streamer->id,
            'streamer_id' => null, 'actor_id' => $owner->id, 'reason' => 'Manual removal', 'created_at' => now(),
        ]);

        $ownership = app(MarketplaceOwnership::class);
        $this->assertSame(1, $ownership->assignForChannel($channel->id));
        $this->assertSame(0, $ownership->assignForChannel($channel->id));
        $this->assertSame(0, $ownership->assignForChannel($other->id));
        $this->assertDatabaseHas('marketplace_orders', ['id' => $eligible, 'streamer_id' => $streamer->id]);
        $this->assertDatabaseHas('marketplace_assignment_history', [
            'marketplace_order_id' => $eligible, 'actor_id' => $owner->id,
            'reason' => 'Automatically assigned using verified listing listing-1',
        ]);
        foreach ([$ambiguous, $unidentified, $foreign, $manual] as $id) {
            $this->assertDatabaseHas('marketplace_orders', ['id' => $id, 'streamer_id' => null]);
        }

        Livewire::test(MarketplaceReconciliation::class)
            ->call('selectOrder', $verified)->call('revokeListingRule')->assertHasNoErrors();
        $future = $order($channel->id, 'future', ['listing-1']);
        $this->assertSame(0, $ownership->assignForChannel($channel->id));
        $this->assertDatabaseHas('marketplace_orders', ['id' => $future, 'streamer_id' => null]);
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

        foreach (['listing-123', 'listing-123', ' listing-123 '] as $listingId) {
            WhatnotLedgerEntry::create([
                'whatnot_channel_id' => $channel->id,
                'whatnot_order_id' => 'fixture-marketplace-ui',
                'transaction_type' => 'Sales',
                'amount' => 10,
                'completed_date' => now(),
                'listing_id' => $listingId,
            ]);
        }

        Livewire::test(MarketplaceReconciliation::class)
            ->assertSee('Listing ID listing-123')
            ->assertSee('Unassigned');
        $this->assertDatabaseCount('marketplace_assignment_history', 0);

        WhatnotLedgerEntry::create([
            'whatnot_channel_id' => $channel->id,
            'whatnot_order_id' => 'fixture-marketplace-ui',
            'transaction_type' => 'Sales',
            'amount' => 10,
            'completed_date' => now(),
            'listing_id' => 'listing-456',
        ]);

        $stale = Livewire::test(MarketplaceReconciliation::class)->call('selectOrder', $orderId);
        $page = Livewire::test(MarketplaceReconciliation::class)
            ->assertSee('Sample marketplace item')->assertSee('Multiple listing IDs on matched ledger activity')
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
        $stale->set('streamerId', null)->set('reason', 'Outdated selection')
            ->call('assign')->assertHasErrors(['orderId']);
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

    public function test_marketplace_scope_and_cancelled_order_guard_apply_to_actions(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'dbellcreations@gmail.com']));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $channel = WhatnotChannel::create(['name' => 'Active marketplace', 'status' => 'active']);
        $other = WhatnotChannel::create(['name' => 'Other marketplace', 'status' => 'active']);
        $streamer = Streamer::create([
            'name' => 'Fixture streamer', 'member_type' => 'streamer', 'status' => 'active',
            'streamer_type' => 'in_house', 'payout_type' => 'flat_rate',
        ]);
        $order = ['snapshot_id' => 1, 'whatnot_order_id' => 'same-id', 'status' => 'cancelled'];
        $localId = DB::table('marketplace_orders')->insertGetId($order + [
            'whatnot_channel_id' => $channel->id, 'item_name' => 'Cancelled fixture item',
        ]);
        $otherId = DB::table('marketplace_orders')->insertGetId($order + [
            'whatnot_channel_id' => $other->id, 'item_name' => 'Outside channel item',
        ]);

        try {
            ChannelContext::setActive($channel->id);
            Livewire::test(MarketplaceReconciliation::class)
                ->assertSee('Cancelled fixture item')->assertSee('Not a sale')->assertDontSee('Outside channel item')
                ->call('selectOrder', $localId)->set('streamerId', $streamer->id)->set('reason', 'Claim')
                ->call('assign')->assertHasErrors(['orderId']);
            Livewire::test(MarketplaceReconciliation::class)->call('selectOrder', $otherId)->assertNotFound();

            $page = Livewire::test(MarketplaceReconciliation::class)->call('selectOrder', $localId)
                ->set('streamerId', $streamer->id)->set('reason', 'Claim');
            ChannelContext::setActive($other->id);
            $page->call('assign')->assertNotFound();
        } finally {
            ChannelContext::setActive(null);
        }

        $this->assertDatabaseCount('marketplace_assignment_history', 0);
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
