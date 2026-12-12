<?php

namespace Tests\Feature;

use App\Models\Show;
use App\Models\User;
use App\Models\WhatnotApiConnection;
use App\Models\WhatnotChannel;
use App\Models\WhatnotLedgerEntry;
use App\Models\WhatnotShowOrder;
use App\Services\WhatnotApiLedgerImporter;
use App\Services\WhatnotApiShowAnalyticsApplier;
use App\Services\WhatnotApiSync;
use App\Services\WhatnotApiVerifier;
use App\Services\WhatnotApiHealth;
use App\Services\WhatnotSellerApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Seller API sync, against responses shaped like the official schemas
 * (developers.whatnot.com/api-reference/openapi.json, reports CSV columns).
 */
class WhatnotApiSyncTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://api.whatnot.com/seller-api/rest/v2';
    private const SHOW_UUID = '086df56b-c77d-436d-bff5-5ac154016aac';
    private const REPORT_URL = 'https://reports.example-presigned.test/financial.csv';
    private const OVERVIEW_URL = 'https://reports.example-presigned.test/overview.csv';
    private const OVERVIEW_CSV = "date,currency,estimated_sales,estimated_earnings,orders_count,follows_count,stream_minutes,viewers_per_hour,average_watch_time_seconds\n2026-11-02,USD,1250.00,1010.40,40,12,185,96,214\n";

    private WhatnotChannel $channel;
    private Show $show;
    private WhatnotApiConnection $connection;
    private array $waits = [];

    protected function setUp(): void
    {
        parent::setUp();
        app()->detectEnvironment(fn () => 'production');
        config()->set('services.whatnot_seller.live_requests_enabled', true);
        config()->set('services.whatnot_seller.contract_verified', true);
        config()->set('services.whatnot_seller.apply_enabled', true);
        config()->set('services.whatnot_seller.base_url', self::BASE);

        $this->channel = WhatnotChannel::create(['name' => 'Vortex', 'whatnot_username' => 'vortex']);
        $this->show = Show::create([
            'whatnot_channel_id' => $this->channel->id, 'whatnot_show_id' => self::SHOW_UUID,
            'title' => 'Friday Breaks', 'show_date' => now()->subDay()->toDateString(),
            'created_by' => User::factory()->create()->id,
        ]);
        $this->connection = WhatnotApiConnection::create([
            'whatnot_channel_id' => $this->channel->id, 'access_token' => 'wn_pat_tk_fixture',
            'enabled' => true, 'sync_enabled' => true,
        ]);
        $sleeper = function (float $s) { $this->waits[] = $s; };
        $this->app->instance(WhatnotSellerApiClient::class, new WhatnotSellerApiClient($sleeper));
    }

    public function test_scheduled_sync_and_financial_backfill_share_the_database_lease(): void
    {
        config()->set('services.whatnot_seller.sync_scheduler_enabled', true);
        Http::fake();
        Http::preventStrayRequests();

        $channelId = $this->channel->id;
        $key = 'whatnot-api-sync:'.$channelId;
        $primary = new \Illuminate\Cache\ArrayStore;
        $reachable = false;
        $oldLock = function () use ($primary, $key, &$reachable) {
            return new \App\Cache\FailoverLock([
                function ($owner) use ($primary, $key, &$reachable) {
                    if (! $reachable) throw new \RuntimeException('Simulated Redis outage');
                    return $primary->lock($key, 1800, $owner);
                },
                fn ($owner) => Cache::store('database')->lock($key, 1800, $owner),
            ], $key, 1800);
        };
        $duringOutage = $oldLock();
        $this->assertTrue($duringOutage->get());

        try {
            $reachable = true;
            $recoveredPrimary = $oldLock();
            $this->assertTrue($recoveredPrimary->get(), 'Legacy failover can take a second physical lease after recovery.');
            $recoveredPrimary->release();

            $this->artisan('whatnot:api-sync-tick', ['--channel' => $channelId, '--mode' => 'fresh', '--wait' => 0])
                ->expectsOutputToContain('sync lock busy')->assertSuccessful();
            $this->artisan('whatnot:api-financial-backfill', ['--channel' => $channelId, '--from' => '2026-11-01', '--to' => '2026-11-02'])
                ->expectsOutputToContain('Channel sync is already active')->assertFailed();
            $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));
            filament()->setCurrentPanel(filament()->getPanel('admin'));
            \Livewire\Livewire::test(\App\Filament\Pages\Shows::class)
                ->call('syncTodaysWhatnotShows')->assertNotified('Whatnot sync completed with issues');
            Http::assertNothingSent();
        } finally {
            $duringOutage->release();
        }
        $available = \App\Support\WhatnotApiChannelLock::forChannel($channelId);
        $this->assertTrue($available->get());
        $available->release();
    }

    public function test_scheduled_sync_backfill_and_manual_sync_fail_closed_without_the_database_lock(): void
    {
        config()->set('services.whatnot_seller.sync_scheduler_enabled', true);
        Http::fake();
        Http::preventStrayRequests();
        // Break only the database lock connection, not ordinary framework caching.
        config()->set('cache.stores.database.lock_connection', 'missing_whatnot_lock_fixture_connection');
        Cache::purge('database');

        $channelId = $this->channel->id;
        $this->artisan('whatnot:api-sync-tick', ['--channel' => $channelId, '--mode' => 'fresh', '--wait' => 0])
            ->expectsOutputToContain('sync lock unavailable; no sync started')->assertFailed();
        $this->artisan('whatnot:api-financial-backfill', ['--channel' => $channelId, '--from' => '2026-11-01', '--to' => '2026-11-02'])
            ->expectsOutputToContain('Channel sync lock unavailable; no backfill started')->assertFailed();

        $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));
        filament()->setCurrentPanel(filament()->getPanel('admin'));
        \Livewire\Livewire::test(\App\Filament\Pages\Shows::class)
            ->call('syncTodaysWhatnotShows')->assertNotified('Whatnot sync completed with issues');
        Http::assertNothingSent();
    }

    private function money(string $amount): array
    {
        return ['amount' => $amount, 'currency' => 'USD'];
    }

    private function order(string $id, string $status = 'completed'): array
    {
        return [
            'id' => $id, 'url' => 'https://www.whatnot.com/dashboard/orders/'.$id, 'status' => $status,
            'show_id' => self::SHOW_UUID, 'transaction_type' => 'auction',
            'buyer' => ['id' => '9', 'username' => 'cardfan', 'display_name' => 'Card Fan'],
            'amounts' => ['subtotal' => $this->money('25'), 'shipping' => $this->money('4.50'), 'tax' => $this->money('2.00'), 'applied_discount' => null, 'total' => $this->money('31.50')],
            'created_at' => now()->subHours(20)->toIso8601ZuluString(), 'updated_at' => now()->subHours(20)->toIso8601ZuluString(), 'cancelled_at' => null,
        ];
    }

    private function analytics(string $status = 'GENERATED'): array
    {
        return [
            'show_id' => self::SHOW_UUID, 'title' => 'Friday Breaks', 'start_time' => now()->subDay()->toIso8601ZuluString(),
            'calculation_status' => $status, 'sales' => $this->money('1250.00'), 'estimated_earnings' => $this->money('1010.40'),
            'orders_count' => 40, 'average_order_value' => $this->money('31.25'), 'giveaway_orders_count' => 6,
            'giveaway_spend' => $this->money('-18.00'), 'show_impression_count' => 900, 'show_clickthrough_rate' => 4.5,
            'buyers_count' => 22, 'first_time_buyers_count' => 7, 'returning_buyers_count' => 15, 'giveaway_winners_count' => 6,
            'first_time_giveaway_winners_count' => 2, 'returning_giveaway_winners_count' => 4, 'buyer_shares_count' => 3,
            'stream_minutes' => 185, 'max_concurrent_viewers' => 61, 'total_views' => 410, 'distinct_viewers_count' => 300, 'average_rating' => 4.9,
        ];
    }

    private function financialCsv(array $rows): string
    {
        $cols = ['transaction_completed_at_utc', 'order_placed_at_utc', 'seller_id', 'transaction_type', 'transaction_message', 'order_id', 'livestream_id', 'buyer_name', 'buyer_state', 'transaction_currency', 'transaction_amount', 'ledger_transaction_id', 'shipment_id'];
        $lines = [implode(',', $cols)];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(fn ($c) => '"'.str_replace('"', '""', (string) ($row[$c] ?? '')).'"', $cols));
        }
        return implode("\n", $lines)."\n";
    }

    private function fakeWhatnot(array $orders, string $csv, string $analyticsStatus = 'GENERATED'): void
    {
        Http::fake(function (Request $request) use ($orders, $csv, $analyticsStatus) {
            $path = str_replace(self::BASE, '', strtok($request->url(), '?'));
            return match (true) {
                $request->url() === self::REPORT_URL => Http::response($csv, 200),
                $request->url() === self::OVERVIEW_URL => Http::response(self::OVERVIEW_CSV, 200),
                $path === '/shipments' => Http::response(['data' => [[
                    'id' => 'sh-1', 'url' => 'https://www.whatnot.com/dashboard/shipments/sh-1', 'status' => 'in_transit', 'fulfillment_method' => 'shipping',
                    'recipient' => ['id' => '9', 'username' => 'cardfan', 'display_name' => null], 'weight' => ['value' => 0.5, 'unit' => 'pound'],
                    'dimensions' => ['length' => 6, 'width' => 4, 'height' => 2, 'unit' => 'inch'], 'signature_required' => false, 'hazardous_material' => null,
                    'tracking' => ['carrier' => 'USPS', 'service' => 'Ground Advantage', 'tracking_code' => '9400111899223344556677', 'last_mile_tracking_code' => null],
                    'documents' => null, 'insurance' => null, 'seller_paid_shipping_cost' => $this->money('0'), 'required_actions' => [], 'dropoff_due' => null,
                    'replacement_shipment_id' => null, 'created_at' => now()->subHours(18)->toIso8601ZuluString(), 'updated_at' => now()->toIso8601ZuluString(),
                ]], 'next_cursor' => null], 200),
                $path === '/shipments/sh-1/items' => Http::response(['data' => [['id' => 'si-1', 'shipment_id' => 'sh-1', 'order_id' => '1485136575', 'order_item_id' => 'it-1',
                    'dimension_profile' => null, 'hazardous_material' => null, 'country_of_origin' => null, 'created_at' => null, 'updated_at' => null]], 'next_cursor' => null], 200),
                $path === '/users/me' => Http::response(['id' => '1', 'username' => 'vortexbreaks', 'display_name' => null], 200),
                $path === '/orders' => Http::response(['data' => $orders, 'next_cursor' => null], 200),
                str_starts_with($path, '/orders/') => Http::response(['data' => [[
                    'id' => 'it-1', 'order_id' => 'x', 'product_id' => '5', 'variant_id' => null, 'product_external_id' => null, 'variant_external_id' => null,
                    'purchased_item' => ['title' => '2025 Topps Chrome Hobby Box', 'description' => 'Sealed', 'sku' => 'TCH-25'],
                    'quantity' => 1, 'unit_price' => $this->money('25'), 'price_includes_tax' => false, 'shipment_id' => null,
                ]], 'next_cursor' => null], 200),
                $path === '/shows' => Http::response(['data' => [[
                    'id' => self::SHOW_UUID, 'title' => 'Friday Breaks', 'url' => 'https://www.whatnot.com/dashboard/lives/edit/'.self::SHOW_UUID,
                    'description' => null, 'status' => 'ended', 'visibility' => 'public', 'scheduled_start_at' => now()->subDay()->toIso8601ZuluString(),
                    'ended_at' => now()->subHours(20)->toIso8601ZuluString(), 'thumbnail' => null, 'created_at' => now()->subDays(3)->toIso8601ZuluString(), 'updated_at' => now()->toIso8601ZuluString(),
                ]], 'next_cursor' => null], 200),
                str_starts_with($path, '/analytics/shows/') => Http::response($this->analytics($analyticsStatus), 200),
                $path === '/reports' && $request->method() === 'POST' && ($request->data()['report_parameters']['report_type'] ?? null) === 'analytics_overview_report'
                    => Http::response(['id' => 'rep-2', 'report_type' => 'analytics_overview_report', 'status' => 'completed', 'report_parameters' => null, 'report_url' => self::OVERVIEW_URL, 'created_at' => now()->toIso8601ZuluString(), 'updated_at' => now()->toIso8601ZuluString()], 201),
                $path === '/reports' && $request->method() === 'POST' => Http::response(['id' => 'rep-1', 'report_type' => 'seller_financial_report', 'status' => 'pending', 'report_parameters' => null, 'report_url' => null, 'created_at' => now()->toIso8601ZuluString(), 'updated_at' => now()->toIso8601ZuluString()], 201),
                $path === '/reports' => Http::response(['data' => [], 'next_cursor' => null], 200),
                $path === '/reports/rep-1' => Http::response(['id' => 'rep-1', 'report_type' => 'seller_financial_report', 'status' => 'completed', 'report_parameters' => null, 'report_url' => self::REPORT_URL, 'created_at' => now()->toIso8601ZuluString(), 'updated_at' => now()->toIso8601ZuluString()], 200),
                default => Http::response(['type' => 'endpoint-not-found'], 404),
            };
        });
    }

    private function tipRow(string $id, string $amount, string $at): array
    {
        return ['transaction_completed_at_utc' => $at, 'transaction_type' => 'TIP', 'livestream_id' => self::SHOW_UUID, 'buyer_name' => 'cardfan', 'transaction_currency' => 'USD', 'transaction_amount' => $amount, 'ledger_transaction_id' => $id];
    }

    public function test_a_rate_limited_request_waits_retry_after_then_succeeds(): void
    {
        Http::fakeSequence(self::BASE.'/users/me*')
            ->push(['type' => 'rate-limited'], 429, ['Retry-After' => '2'])
            ->push(['id' => '1', 'username' => 'vortexbreaks'], 200);

        $response = app(WhatnotSellerApiClient::class)->call($this->connection, 'me');

        $this->assertTrue($response->successful());
        $this->assertGreaterThanOrEqual(2.0, $this->waits[0]);
    }

    public function test_marketplace_item_titles_are_enriched_without_creating_a_show_sale(): void
    {
        Http::preventStrayRequests();
        config()->set('services.whatnot_seller.ledger_start', now()->subDays(10)->toDateString());
        $marketplace = array_replace($this->order('1485136575'), ['show_id' => null, 'transaction_type' => 'buy_it_now']);
        $this->fakeWhatnot([$marketplace], $this->financialCsv([]));

        $result = app(WhatnotApiSync::class)->run($this->connection, days: 3, dryRun: false);

        $this->assertSame([], $result['errors']);
        $this->assertSame(1, $result['order_items']['filled']);
        $this->assertDatabaseHas('marketplace_orders', [
            'whatnot_channel_id' => $this->channel->id,
            'whatnot_order_id' => '1485136575',
            'item_name' => '2025 Topps Chrome Hobby Box',
            'streamer_id' => null,
        ]);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), self::BASE.'/orders/1485136575/items'));
        $this->assertSame(0, WhatnotShowOrder::count());
        $this->assertDatabaseCount('payouts', 0);
    }

    public function test_a_full_sync_fills_orders_items_show_figures_and_ledger_tips(): void
    {
        config()->set('services.whatnot_seller.ledger_start', now()->subDays(10)->toDateString());
        $this->fakeWhatnot([$this->order('1485136575'), $this->order('1485136576', 'cancelled')], $this->financialCsv([
            $this->tipRow('L-1', '5.00', now()->subHours(20)->format('Y-m-d H:i:s')),
            ['transaction_completed_at_utc' => now()->subHours(19)->format('Y-m-d H:i:s'), 'transaction_type' => 'ORDER_EARNINGS', 'order_id' => '1485136575', 'livestream_id' => self::SHOW_UUID, 'transaction_currency' => 'USD', 'transaction_amount' => '21.30', 'ledger_transaction_id' => 'L-2', 'buyer_state' => 'TX'],
        ]));

        $result = app(WhatnotApiSync::class)->run($this->connection, days: 3, dryRun: false);

        $this->assertSame([], $result['errors']);
        $order = WhatnotShowOrder::sole();
        $this->assertSame('1485136575', $order->whatnot_order_id);
        $this->assertSame('2025 Topps Chrome Hobby Box', $order->item_name);
        $this->assertSame('cardfan', $order->buyer_username);
        $this->assertSame(self::SHOW_UUID, $order->raw_data['livestream_id']);

        $show = $this->show->fresh();
        $this->assertEquals(1250.00, (float) $show->gross_revenue);
        $this->assertEquals(1010.40, (float) $show->whatnot_net);
        $this->assertSame(185, (int) $show->show_duration);

        $tip = WhatnotLedgerEntry::where('dedup_key', 'wn_api:L-1')->sole();
        $this->assertSame('Tip', $tip->transaction_type);
        $this->assertSame(self::SHOW_UUID, $tip->raw_data['livestream_id']);
        $this->assertArrayNotHasKey('buyer_state', WhatnotLedgerEntry::where('dedup_key', 'wn_api:L-2')->sole()->raw_data);

        $this->assertSame('9400111899223344556677', $order->fresh()->tracking_number);
        $this->assertSame('in_transit', $order->fresh()->shipping_status);
        $this->assertEquals(8.0, (float) $order->fresh()->shipment_weight_oz);
        $this->assertDatabaseHas('whatnot_daily_overviews', ['whatnot_channel_id' => $this->channel->id, 'date' => '2026-11-02', 'follows_count' => 12, 'viewers_per_hour' => 96]);
        $this->assertDatabaseHas('show_change_logs', ['show_id' => $this->show->id, 'field_name' => 'gross_revenue', 'source' => 'whatnot_api']);

        // Running again adds nothing.
        app(WhatnotApiSync::class)->run($this->connection, days: 3, dryRun: false);
        $this->assertSame(1, WhatnotShowOrder::count());
        $this->assertSame(2, WhatnotLedgerEntry::count());
    }

    public function test_a_preview_reads_everything_and_writes_nothing(): void
    {
        config()->set('services.whatnot_seller.ledger_start', now()->subDays(10)->toDateString());
        $this->fakeWhatnot([$this->order('1485136575')], $this->financialCsv([$this->tipRow('L-1', '5.00', now()->subHours(20)->format('Y-m-d H:i:s'))]));

        $result = app(WhatnotApiSync::class)->run($this->connection, days: 3, dryRun: true);

        $this->assertSame(1, $result['orders']['created']);
        $this->assertSame(1, $result['ledger']['created']);
        $this->assertSame(0, WhatnotShowOrder::count());
        $this->assertSame(0, WhatnotLedgerEntry::count());
        $this->assertEquals(0.0, (float) $this->show->fresh()->gross_revenue); // column defaults to 0.00
    }

    public function test_ledger_rows_wait_for_the_chosen_start_date(): void
    {
        $csv = $this->financialCsv([$this->tipRow('L-1', '5.00', now()->subDay()->format('Y-m-d H:i:s'))]);

        $none = app(WhatnotApiLedgerImporter::class)->import($this->channel->id, $csv, dryRun: false);
        $this->assertSame(1, $none['counts']['before_start']);

        config()->set('services.whatnot_seller.ledger_start', now()->subDays(2)->toDateString());
        $later = app(WhatnotApiLedgerImporter::class)->import($this->channel->id, $csv, dryRun: false);
        $this->assertSame(1, $later['counts']['created']);
    }

    public function test_a_tip_the_scraper_already_has_is_linked_not_doubled(): void
    {
        config()->set('services.whatnot_seller.ledger_start', now()->subDays(2)->toDateString());
        $when = now()->subDay();
        $scraped = WhatnotLedgerEntry::create(['whatnot_channel_id' => $this->channel->id, 'created_date' => $when->copy()->setTimezone(config('app.timezone'))->addMinute()->toDateTimeString(),
            'amount' => 5.00, 'transaction_type' => 'Tip', 'dedup_key' => md5('scraped-tip'), 'raw_data' => []]);

        $result = app(WhatnotApiLedgerImporter::class)->import($this->channel->id,
            $this->financialCsv([$this->tipRow('L-1', '5.00', $when->copy()->utc()->format('Y-m-d H:i:s'))]), dryRun: false);

        $this->assertSame(1, $result['counts']['linked']);
        $this->assertSame(1, WhatnotLedgerEntry::count());
        $this->assertSame(self::SHOW_UUID, $scraped->fresh()->raw_data['livestream_id']);
    }

    public function test_distinct_api_tips_cannot_claim_the_same_scraper_row(): void
    {
        config()->set('services.whatnot_seller.ledger_start', now()->subDays(3)->toDateString());
        $when = now()->subDay();
        $scraped = WhatnotLedgerEntry::create([
            'whatnot_channel_id' => $this->channel->id,
            'created_date' => $when->copy()->setTimezone(config('app.timezone'))->toDateTimeString(),
            'amount' => 5, 'transaction_type' => 'Tip',
            'dedup_key' => md5('shared-candidate'), 'raw_data' => [],
        ]);
        $at = $when->copy()->utc()->format('Y-m-d H:i:s');
        $csv = $this->financialCsv([
            $this->tipRow('TIP-A', '5.00', $at),
            $this->tipRow('TIP-A', '5.00', $at),
            $this->tipRow('TIP-B', '5.00', $at),
        ]);
        $importer = app(WhatnotApiLedgerImporter::class);
        $preview = $importer->import($this->channel->id, $csv, dryRun: true);
        $this->assertSame(1, $preview['counts']['linked']);
        $this->assertSame(1, $preview['counts']['created']);
        $this->assertSame(1, $preview['counts']['unchanged']);
        $this->assertSame(1, WhatnotLedgerEntry::count());

        $actual = $importer->import($this->channel->id, $csv, dryRun: false);
        $this->assertSame(1, $actual['counts']['linked']);
        $this->assertSame(1, $actual['counts']['created']);
        $this->assertSame(2, WhatnotLedgerEntry::count());
        $this->assertSame('TIP-A', $scraped->fresh()->raw_data['ledger_transaction_id']);
        $this->assertDatabaseHas('whatnot_ledger_entries', ['dedup_key' => 'wn_api:TIP-B']);
        $importer->import($this->channel->id, $csv, dryRun: false);
        $this->assertSame(2, WhatnotLedgerEntry::count());
        $this->assertEquals(10.0, (float) WhatnotLedgerEntry::sum('amount'));
    }

    public function test_ledger_rejects_missing_completion_timestamp(): void
    {
        config()->set('services.whatnot_seller.ledger_start', now()->subDays(3)->toDateString());
        $csv = $this->financialCsv([$this->tipRow('NO-DATE', '5.00', '')]);
        $result = app(WhatnotApiLedgerImporter::class)->import($this->channel->id, $csv, dryRun: false);
        $this->assertSame(1, $result['counts']['invalid']);
        $this->assertSame(0, WhatnotLedgerEntry::count());
    }

    public function test_analytics_not_ready_change_nothing_and_a_locked_show_is_flagged(): void
    {
        $applier = app(WhatnotApiShowAnalyticsApplier::class);
        $this->assertSame('not_ready', $applier->apply($this->channel->id, $this->analytics('PENDING'), dryRun: false)['outcome']);
        $this->assertEquals(0.0, (float) $this->show->fresh()->gross_revenue); // column defaults to 0.00

        $this->show->forceFill(['status' => 'reconciled', 'gross_revenue' => 1200])->save();
        $this->assertSame('updated', $applier->apply($this->channel->id, $this->analytics(), dryRun: false)['outcome']);
        $show = $this->show->fresh();
        $this->assertEquals(1250.00, (float) $show->gross_revenue);
        $this->assertTrue((bool) $show->financials_revised_after_lock);
        $this->assertStringContainsString('Seller API', (string) $show->revision_notes);
    }

    public function test_test_connection_names_a_missing_permission(): void
    {
        Http::fake(function (Request $request) {
            $path = str_replace(self::BASE, '', strtok($request->url(), '?'));
            return match ($path) {
                '/users/me' => Http::response(['id' => '1', 'username' => 'vortexbreaks'], 200),
                '/reports' => Http::response(['type' => 'missing-scope', 'title' => 'Missing scope', 'status' => 403, 'required_scopes' => ['read:reports']], 403),
                default => Http::response(['data' => [], 'next_cursor' => null], 200),
            };
        });

        $result = app(WhatnotApiHealth::class)->check($this->connection);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('vortexbreaks', $result['message']);
        $this->assertStringContainsString('read:reports', $result['message']);
    }

    public function test_verification_reports_matching_numbers(): void
    {
        $this->show->forceFill(['gross_revenue' => 1250.00])->save();
        WhatnotShowOrder::create(['show_id' => $this->show->id, 'whatnot_order_id' => '1485136575', 'item_name' => 'Box', 'quantity' => 1]);
        WhatnotLedgerEntry::create(['whatnot_channel_id' => $this->channel->id, 'completed_date' => now()->subHours(20)->toDateTimeString(), 'amount' => 5.00, 'transaction_type' => 'Tip', 'dedup_key' => md5('t'), 'raw_data' => []]);
        $this->fakeWhatnot([$this->order('1485136575')], $this->financialCsv([$this->tipRow('L-1', '5.00', now()->subHours(20)->format('Y-m-d H:i:s'))]));

        $report = app(WhatnotApiVerifier::class)->verify($this->connection, 7);

        $this->assertSame([], $report['problems']);
        $this->assertSame(1, $report['shows'][0]['matching_order_ids']);
        $this->assertSame('ok', $report['shows'][0]['status']);
        $this->assertStringContainsString('Safe to turn on', $report['verdict']);
    }

    public function test_an_existing_show_without_an_id_is_linked_by_title_and_date_and_logged(): void
    {
        $old = Show::create(['whatnot_channel_id' => $this->channel->id, 'title' => 'Sunday Rips', 'show_date' => '2026-03-01', 'import_source' => 'auto_whatnot', 'created_by' => $this->show->created_by]);
        $api = ['id' => '1b4e28ba-2fa1-11d2-883f-0016d3cca427', 'title' => 'Sunday Rips', 'url' => 'https://www.whatnot.com/dashboard/lives/edit/1b4e28ba-2fa1-11d2-883f-0016d3cca427',
            'status' => 'ended', 'scheduled_start_at' => '2026-03-01T20:00:00.000Z', 'ended_at' => '2026-03-01T23:00:00.000Z'];

        $result = app(\App\Services\WhatnotApiShowImporter::class)->import($this->channel->id, $api, dryRun: false);

        $this->assertSame('linked', $result['outcome']);
        $this->assertSame($old->id, $result['show_id']);
        $this->assertSame('1b4e28ba-2fa1-11d2-883f-0016d3cca427', $old->fresh()->whatnot_show_id);
        $this->assertDatabaseHas('show_change_logs', ['show_id' => $old->id, 'field_name' => 'whatnot_show_id', 'source' => 'whatnot_api']);
    }

    public function test_a_scheduled_show_is_created_ahead_and_a_reschedule_and_rename_are_logged(): void
    {
        $importer = app(\App\Services\WhatnotApiShowImporter::class);
        $id = '2c4e28ba-2fa1-11d2-883f-0016d3cca427';
        $created = $importer->import($this->channel->id, ['id' => $id, 'title' => 'Friday Night Breaks', 'status' => 'scheduled', 'scheduled_start_at' => '2026-12-04T01:00:00.000Z'], dryRun: false);
        $this->assertSame('created', $created['outcome']);
        $show = Show::findOrFail($created['show_id']);
        $this->assertSame('draft', $show->status);
        $this->assertSame('2026-12-03', $show->show_date->toDateString()); // 7pm Central on the 3rd

        $importer->import($this->channel->id, ['id' => $id, 'title' => 'Friday Night Mega Breaks', 'status' => 'scheduled', 'scheduled_start_at' => '2026-12-05T01:00:00.000Z'], dryRun: false);
        $show->refresh();
        $this->assertSame('Friday Night Mega Breaks', $show->title);
        $this->assertSame('2026-12-04', $show->show_date->toDateString());
        $this->assertDatabaseHas('show_change_logs', ['show_id' => $show->id, 'field_name' => 'title', 'old_value' => 'Friday Night Breaks', 'source' => 'whatnot_api']);
        $this->assertDatabaseHas('show_change_logs', ['show_id' => $show->id, 'field_name' => 'show_date', 'source' => 'whatnot_api']);
    }

    public function test_the_backfill_fills_history_and_only_adds_ledger_rows_on_days_the_scraper_missed(): void
    {
        $covered = now()->subHours(20);
        // A scraper sale at the same moment (same local day), a different transaction.
        WhatnotLedgerEntry::create(['whatnot_channel_id' => $this->channel->id, 'completed_date' => $covered->copy()->setTimezone(config('app.timezone'))->toDateTimeString(), 'amount' => 50, 'transaction_type' => 'Sales', 'dedup_key' => md5('scraped-sale'), 'raw_data' => []]);
        $this->fakeWhatnot([$this->order('1485136575')], $this->financialCsv([
            $this->tipRow('L-1', '5.00', $covered->copy()->utc()->format('Y-m-d H:i:s')),            // scraper covered that day, no exact match
            $this->tipRow('L-2', '7.00', now()->subDays(5)->utc()->format('Y-m-d H:i:s')),           // a day the scraper has nothing for
        ]));

        $result = app(\App\Services\WhatnotApiBackfill::class)->run($this->connection, now()->subDays(10)->startOfDay(), dryRun: false);

        $this->assertSame([], $result['errors']);
        $this->assertSame(1, WhatnotShowOrder::count());
        $this->assertTrue(WhatnotLedgerEntry::where('dedup_key', 'wn_api:L-2')->exists());
        $this->assertFalse(WhatnotLedgerEntry::where('dedup_key', 'wn_api:L-1')->exists());
        $this->assertSame(1, $result['steps']['ledger']['covered_day_unmatched']);
        $this->assertEquals(1250.00, (float) $this->show->fresh()->gross_revenue);
    }

    public function test_the_review_page_lists_api_changes(): void
    {
        $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));
        \App\Models\ShowChangeLog::create(['show_id' => $this->show->id, 'field_name' => 'gross_revenue', 'old_value' => '1200', 'new_value' => '1250', 'changed_by' => 'system', 'source' => 'whatnot_api']);

        \Livewire\Livewire::test(\App\Filament\Pages\WhatnotApiChanges::class)
            ->assertSee('Friday Breaks')->assertSee('1250');
    }

    public function test_a_carrier_adjustment_reaches_its_show_through_the_shipment_and_shows_as_after_the_show(): void
    {
        config()->set('services.whatnot_seller.ledger_start', now()->subDays(10)->toDateString());
        WhatnotShowOrder::create(['show_id' => $this->show->id, 'whatnot_order_id' => '1485136575', 'whatnot_shipment_id' => 'sh-9', 'item_name' => 'Box', 'quantity' => 1]);
        $later = now()->addHours(30)->utc()->format('Y-m-d H:i:s'); // after the show (yesterday) ended

        $result = app(WhatnotApiLedgerImporter::class)->import($this->channel->id, $this->financialCsv([
            ['transaction_completed_at_utc' => $later, 'transaction_type' => 'CARRIER_ADJUSTMENT', 'transaction_currency' => 'USD',
             'transaction_amount' => '-4.10', 'ledger_transaction_id' => 'L-9', 'shipment_id' => 'sh-9'],
        ]), dryRun: false);

        $this->assertSame(1, $result['counts']['show_via_shipment']);
        $entry = WhatnotLedgerEntry::where('dedup_key', 'wn_api:L-9')->sole();
        $this->assertSame(self::SHOW_UUID, $entry->raw_data['livestream_id']);
        $this->assertSame('shipping', app(\App\Services\LedgerAttributionService::class)->suggestedCategory($entry));

        $summary = app(\App\Services\ShowLedgerSummary::class)->for($this->show->fresh());
        $this->assertCount(1, $summary['after_show']);
        $this->assertEquals(-4.10, $summary['after_show_net']);
    }

    public function test_the_show_thumbnail_is_kept_through_the_cover_pipeline(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        app(\App\Services\WhatnotApiShowImporter::class)->import($this->channel->id, [
            'id' => self::SHOW_UUID, 'title' => 'Friday Breaks', 'status' => 'ended', 'scheduled_start_at' => now()->subDay()->toIso8601ZuluString(),
            'thumbnail' => ['id' => '1', 'url' => 'https://images.whatnot.com/abc.jpeg?signature=one', 'alt' => null],
        ], dryRun: false);

        $this->assertSame('https://images.whatnot.com/abc.jpeg?signature=one', $this->show->fresh()->raw_import_payload['cover_image_url']);
    }
}
