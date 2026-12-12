<?php

namespace Tests;

use App\Support\AdminModules;
use App\Support\ChannelContext;
use App\Support\NavVisibility;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        $config = $app['config'];
        $driver = $config->get('database.default');
        $connection = $config->get("database.connections.{$driver}", []);
        $isolatedDatabase = empty($connection['url']) && (
            ($driver === 'sqlite' && ($connection['database'] ?? null) === ':memory:')
            || ($driver === 'mysql'
                && getenv('VORTEX_TEST_MYSQL') === '1'
                && ($connection['host'] ?? null) === '127.0.0.1'
                && ($connection['database'] ?? null) === 'vortexops_test'
                && ($connection['username'] ?? null) === 'vortexops'
                && empty($connection['unix_socket'])
                && empty($connection['read'])
                && empty($connection['write']))
        );

        if (! $app->environment('testing')
            || ! $isolatedDatabase
            || $app['config']->get('cache.default') !== 'array'
            || $app['config']->get('session.driver') !== 'array'
            || $app['config']->get('mail.default') !== 'array'
            || $app['config']->get('queue.default') !== 'sync') {
            throw new \RuntimeException('Tests require an isolated SQLite or dedicated loopback MySQL test database, array cache/session/mail, and a sync queue.');
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Tests must declare HTTP dependencies; signed-in page sweeps must
        // never wait on or send requests to a real AI or seller service.
        \Illuminate\Support\Facades\Http::preventStrayRequests();

        // ChannelContext memoizes per-request (a real request only ever runs
        // once, so this is invisible in production) — but PHPUnit runs many
        // test methods in the same PHP process, so a leftover memo from a
        // previous test would otherwise leak into this one's session state.
        ChannelContext::flushMemo();
        \App\Support\BusinessContext::flushMemo();

        // Same hazard, and a nastier one: role visibility is memoised too, and
        // RefreshDatabase rolls back the settings row without touching the
        // static holding its value. A test that configured a role left the next
        // one reading an allow-list whose backing row no longer exists, which
        // surfaced as unrelated pages 403ing several files later.
        NavVisibility::flushMemo();

        // And the third of the same kind. Which modules are switched on is
        // memoised per request as well, so a test that turned modules off left
        // every module-gated page closed for whatever ran next — which reads as
        // dozens of unrelated pages suddenly answering 403, in files that never
        // mention modules. Exactly the shape of the visibility leak above, and
        // just as misleading to chase.
        AdminModules::flushMemo();

        // The same hazard one layer down, and the one the memo flushes above
        // cannot reach: Setting::get() caches every key for an hour, the test
        // store is `array` and so lives as long as the PHP process, and
        // RefreshDatabase rolls back the rows behind it without touching it. A
        // test that changed a setting left the next reading a cached value
        // whose row no longer exists — modules appearing switched off in files
        // that never mention modules, and pages 403ing for the owner, who the
        // visibility gate exempts entirely.
        \Illuminate\Support\Facades\Cache::flush();
    }

    /**
     * Switch modules on for a test that exercises their pages.
     *
     * A migration seeds enabled_admin_modules with a shell-phase subset that
     * leaves purchasing, reporting and shipments off, so those pages answer 403
     * for everyone — the owner included — the moment the module gate is read
     * honestly. Tests covering them used to pass anyway: the enabled list is
     * memoised, the panel reads it while booting (before migrations have run
     * and the row exists), and the defaults it fell back to then stood for the
     * whole process. Say which modules the test needs instead of inheriting
     * whatever that race produced.
     *
     * @param array<int, string>|null $slugs  null enables every defined module
     */
    protected function enableAdminModules(?array $slugs = null): void
    {
        \App\Models\Setting::set(
            'enabled_admin_modules',
            json_encode($slugs ?? array_keys(\App\Support\AdminModules::definitions())),
        );

        \App\Support\AdminModules::flushMemo();
    }
}
