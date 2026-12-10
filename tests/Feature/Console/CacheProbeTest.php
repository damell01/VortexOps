<?php

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** cache:probe — the deploy's gate before moving the cache to Redis. */
class CacheProbeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_working_store_passes(): void
    {
        $this->artisan('cache:probe', ['store' => 'array'])->assertExitCode(0);
    }

    public function test_a_store_that_cannot_connect_fails_instead_of_throwing(): void
    {
        config(['cache.stores.broken' => ['driver' => 'redis', 'connection' => 'nowhere']]);

        $this->artisan('cache:probe', ['store' => 'broken'])->assertExitCode(1);
    }

    public function test_it_waits_while_a_database_lock_is_held(): void
    {
        $lock = Cache::store('database')->lock('whatnot-browser', 60);
        $this->assertTrue($lock->get());

        $this->artisan('cache:probe', ['store' => 'array', '--locks-free' => true])->assertExitCode(2);

        $lock->release();
        $this->artisan('cache:probe', ['store' => 'array', '--locks-free' => true])->assertExitCode(0);
    }

    public function test_production_cache_falls_back_to_mysql_when_redis_refuses(): void
    {
        // Nothing listens on port 1: the same "Connection refused" Production
        // hit when its Redis server went down.
        config([
            'database.redis.client' => 'predis',
            'database.redis.down' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'timeout' => 1],
            'cache.stores.redis.connection' => 'down',
            'cache.stores.redis.lock_connection' => 'down',
        ]);

        $cache = Cache::store('redis_failover');
        $cache->put('settings:modules', 'inventory', 60);
        $this->assertSame('inventory', $cache->get('settings:modules'));
        $this->assertSame('inventory', Cache::store('database')->get('settings:modules'), 'it landed in MySQL');

        $lock = $cache->lock('whatnot-sync', 10);
        $this->assertTrue($lock->get());
        $this->assertFalse($cache->lock('whatnot-sync', 10)->get(), 'a second run is still kept out');
        $this->assertTrue($cache->restoreLock('whatnot-sync', $lock->owner())->isOwnedByCurrentProcess());
        $this->assertTrue($cache->restoreLock('whatnot-sync', $lock->owner())->release(), 'released by owner from another process');
        $this->assertTrue($cache->lock('whatnot-sync', 10)->get());

        $this->artisan('cache:probe', ['store' => 'redis_failover'])->assertExitCode(0);
    }

    public function test_the_app_boots_with_production_cache_store(): void
    {
        // Other providers read the cache while booting; the failover_locks
        // driver must exist by then (a deploy once died on "not supported").
        $result = \Illuminate\Support\Facades\Process::path(base_path())
            ->env(['CACHE_STORE' => 'redis_failover', 'REDIS_CLIENT' => 'predis', 'REDIS_PORT' => '1', 'APP_ENV' => 'local'])
            ->run([PHP_BINARY, 'artisan', 'about', '--only=cache']);

        $this->assertStringNotContainsString('not supported', $result->output().$result->errorOutput());
        $this->assertTrue($result->successful(), $result->errorOutput());
    }
}
