<?php

namespace Tests\Feature;

use App\Models\WhatnotApiConnection;
use App\Models\WhatnotChannel;
use App\Services\WhatnotApiReadOnlySync;
use App\Services\WhatnotSellerApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class WhatnotApiSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private function connection(): WhatnotApiConnection
    {
        $channel = WhatnotChannel::create(['name' => 'Test Seller', 'whatnot_username' => 'test-seller']);
        return WhatnotApiConnection::create([
            'whatnot_channel_id' => $channel->id,
            'access_token' => 'fixture-token-not-a-real-key',
            'enabled' => false,
            'sync_enabled' => false,
        ]);
    }

    /** Capture refuses to run outside production with live requests switched on. */
    private function allowLiveCapture(): void
    {
        app()->detectEnvironment(fn () => 'production');
        config()->set('services.whatnot_seller.live_requests_enabled', true);
    }

    public function test_live_api_is_blocked_in_non_production_even_with_credentials(): void
    {
        $connection = $this->connection();
        config()->set('services.whatnot_seller.live_requests_enabled', true);
        Http::fake();
        $this->expectException(RuntimeException::class);
        app(WhatnotSellerApiClient::class)->get($connection, 'shows');
    }

    public function test_tokens_are_encrypted_and_hidden(): void
    {
        $connection = $this->connection();
        $this->assertNotSame('fixture-token-not-a-real-key', $connection->getRawOriginal('access_token'));
        $this->assertSame('fixture-token-not-a-real-key', $connection->fresh()->access_token);
        $this->assertArrayNotHasKey('access_token', $connection->toArray());
    }

    public function test_capture_is_idempotent_and_does_not_touch_financial_tables(): void
    {
        $connection = $this->connection();
        app()->detectEnvironment(fn () => 'production');
        config()->set('services.whatnot_seller.live_requests_enabled', true);
        Http::fake(['*' => Http::response(['data' => [['id' => 'fixture-show']]], 200)]);
        $service = app(WhatnotApiReadOnlySync::class);
        $client = app(WhatnotSellerApiClient::class);
        $first = $service->capture($connection, 'shows', $client);
        $second = $service->capture($connection, 'shows', $client);
        $this->assertTrue($first['ok']);
        $this->assertTrue($first['saved']);
        $this->assertTrue($second['ok']);
        $this->assertFalse($second['saved']);
        $this->assertSame(1, DB::table('whatnot_api_snapshots')->count());
        $stored = DB::table('whatnot_api_snapshots')->first()->payload;
        $this->assertStringNotContainsString('fixture-show', $stored);
        $this->assertStringContainsString('fixture-show', \Illuminate\Support\Facades\Crypt::decryptString($stored));
        // Duplicate payloads intentionally produce neither another snapshot nor
        // another captured audit row, keeping recurring sync storage bounded.
        $this->assertSame(1, DB::table('whatnot_api_sync_audits')->count());
        $this->assertSame('captured', DB::table('whatnot_api_sync_audits')->value('status'));
        $this->assertSame(0, DB::table('whatnot_ledger_entries')->count());
        $this->assertSame(0, DB::table('shows')->count());
    }

    public function test_failed_response_is_not_saved(): void
    {
        $connection = $this->connection();
        $this->allowLiveCapture();
        Http::fake(['*' => Http::response(['error' => 'unauthorized'], 401)]);
        $result = app(WhatnotApiReadOnlySync::class)->capture($connection, 'orders', app(WhatnotSellerApiClient::class));
        $this->assertFalse($result['ok']);
        $this->assertSame(0, DB::table('whatnot_api_snapshots')->count());
    }

    public function test_unsupported_resource_is_rejected_before_network_call(): void
    {
        $this->expectException(RuntimeException::class);
        app(WhatnotApiReadOnlySync::class)->capture($this->connection(), 'payouts', app(WhatnotSellerApiClient::class));
    }
    public function test_inspection_returns_schema_but_never_customer_values(): void
    {
        $connection = $this->connection();
        $this->allowLiveCapture();
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'private-order-123', 'buyer_email' => 'buyer@example.test', 'status' => 'shipped'],
        ]], 200)]);
        $sync = app(WhatnotApiReadOnlySync::class);
        $sync->capture($connection, 'orders', app(WhatnotSellerApiClient::class));

        $inspection = $sync->inspect($connection->whatnot_channel_id, 'orders');
        $this->assertCount(1, $inspection);
        $this->assertSame(1, $inspection[0]['data_count']);
        $this->assertContains('buyer_email', $inspection[0]['item_keys']);
        $this->assertStringNotContainsString('buyer@example.test', json_encode($inspection));
        $this->assertStringNotContainsString('private-order-123', json_encode($inspection));
        $this->assertSame(0, DB::table('whatnot_ledger_entries')->count());
    }

    public function test_inspection_rejects_tampered_snapshot(): void
    {
        $connection = $this->connection();
        $this->allowLiveCapture();
        Http::fake(['*' => Http::response(['data' => []], 200)]);
        $sync = app(WhatnotApiReadOnlySync::class);
        $sync->capture($connection, 'orders', app(WhatnotSellerApiClient::class));
        DB::table('whatnot_api_snapshots')->update(['payload_sha256' => str_repeat('0', 64)]);

        $this->expectException(RuntimeException::class);
        $sync->inspect($connection->whatnot_channel_id, 'orders');
    }

    public function test_show_preview_only_matches_exact_channel_scoped_identifiers(): void
    {
        $connection = $this->connection();
        app()->detectEnvironment(fn () => 'production');
        config()->set('services.whatnot_seller.live_requests_enabled', true);
        $live = '11111111-1111-4111-8111-111111111111';
        Http::fake(['*' => Http::response(['data' => [
            ['id' => $live],
            ['id' => '22222222-2222-4222-8222-222222222222'],
            ['id' => 'not-a-live-id'],
        ]], 200)]);
        $sync = app(WhatnotApiReadOnlySync::class);
        $sync->capture($connection, 'shows', app(WhatnotSellerApiClient::class));
        $snapshotId = DB::table('whatnot_api_snapshots')->value('id');

        $preview = $sync->previewShows($connection->whatnot_channel_id, $snapshotId);
        $this->assertSame(0, $preview['counts']['matched']);
        $this->assertSame(2, $preview['counts']['unmatched']);
        $this->assertSame(1, $preview['counts']['invalid']);
        $this->assertFalse($preview['writes_performed']);
        $this->assertSame(0, DB::table('shows')->count());
        $this->assertSame(0, DB::table('whatnot_ledger_entries')->count());
    }

    public function test_order_preview_reports_coverage_without_financial_mutations(): void
    {
        $connection = $this->connection();
        app()->detectEnvironment(fn () => 'production');
        config()->set('services.whatnot_seller.live_requests_enabled', true);
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'order-123'],
            ['id' => 'order-123'],
            ['id' => 'order-456'],
            ['id' => null],
        ]], 200)]);
        $sync = app(WhatnotApiReadOnlySync::class);
        $sync->capture($connection, 'orders', app(WhatnotSellerApiClient::class));
        $id = DB::table('whatnot_api_snapshots')->value('id');
        $preview = $sync->previewOrders($connection->whatnot_channel_id, $id);
        $this->assertSame(2, $preview['counts']['new_order_id']);
        $this->assertSame(1, $preview['counts']['duplicate_source_id']);
        $this->assertSame(1, $preview['counts']['invalid']);
        $this->assertFalse($preview['show_attribution_verified']);
        $this->assertFalse($preview['writes_performed']);
        $this->assertSame(0, DB::table('whatnot_ledger_entries')->count());
    }

}
