<?php

use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\CrossChannelPayoutFixture;

$root = dirname(__DIR__, 2);

// Never bootstrap or migrate a developer's or deployed application's database.
if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'mysql'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_PORT') !== '3306'
    || getenv('DB_DATABASE') !== 'vortexops_payout_report_ci'
    || getenv('DB_USERNAME') !== 'vortexops'
    || getenv('DB_URL') !== ''
    || getenv('DB_SOCKET') !== ''
    || getenv('CACHE_STORE') !== 'array'
    || getenv('SESSION_DRIVER') !== 'array'
    || getenv('MAIL_MAILER') !== 'array'
    || getenv('QUEUE_CONNECTION') !== 'sync'
    || is_file($root.'/bootstrap/cache/config.php')) {
    throw new RuntimeException('Refusing to migrate outside the MySQL CI service.');
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

if (! $app->environment('testing') || config('database.default') !== 'mysql'
    || config('cache.default') !== 'array' || config('session.driver') !== 'array'
    || config('mail.default') !== 'array' || config('queue.default') !== 'sync') {
    throw new RuntimeException('Expected Laravel testing mode with MySQL.');
}

$db = $app['db']->connection();
$cfg = $db->getConfig();
if ($cfg['driver'] !== 'mysql' || $cfg['host'] !== '127.0.0.1'
    || (int) $cfg['port'] !== 3306 || $cfg['database'] !== 'vortexops_payout_report_ci'
    || $cfg['username'] !== 'vortexops' || ! empty($cfg['url'])
    || ! empty($cfg['unix_socket']) || isset($cfg['read']) || isset($cfg['write'])) {
    throw new RuntimeException('Laravel resolved a database other than the MySQL CI service.');
}

$server = $db->selectOne('SELECT DATABASE() AS db, VERSION() AS server_version, CURRENT_USER() AS service_account');
$tables = $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE()');
if ($server->db !== 'vortexops_payout_report_ci' || ! str_starts_with($server->server_version, '8.4.')
    || ! str_starts_with($server->service_account, 'vortexops@') || (int) $tables->n !== 0) {
    throw new RuntimeException('Expected an empty MySQL 8.4 schema owned by the CI service account.');
}

Illuminate\Support\Facades\Http::preventStrayRequests();
$status = $kernel->call('migrate', ['--no-interaction' => true], new Symfony\Component\Console\Output\ConsoleOutput());
if ($status !== 0) {
    exit($status);
}

$migrator = $app['migrator'];
$expected = array_keys($migrator->getMigrationFiles(database_path('migrations')));
$applied = $migrator->getRepository()->getRan();
if ($expected === [] || array_diff($expected, $applied) !== []) {
    throw new RuntimeException('The MySQL migration ledger is missing repository migrations.');
}

printf("MySQL %s: verified %d repository migrations on a fresh schema.\n", $server->server_version, count($expected));


// Only this job's disposable MySQL service contains these synthetic fixtures.
['business_id' => $businessId, 'channel_ids' => $channelIds] = $db->transaction(
    fn () => CrossChannelPayoutFixture::seed(),
);

// Let MySQL reject any persistent-table write while running the actual command.
$db->statement('SET TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    $out = new BufferedOutput();
    $status = $kernel->call('report:cross-channel-payouts', [
        'business' => (string) $businessId,
        'from' => CrossChannelPayoutFixture::FROM,
        'until' => CrossChannelPayoutFixture::UNTIL,
        '--channel' => $channelIds,
        '--json' => true,
    ], $out);
    if ($status !== 0) {
        throw new RuntimeException('The cross-channel report command did not exit successfully.');
    }
    $result = json_decode($out->fetch(), true, flags: JSON_THROW_ON_ERROR);
    if ($result['business_id'] !== $businessId
        || $result['channel_ids'] !== $channelIds
        || $result['ledger_totals_added_to_paid'] !== false
        || array_column($result['rows'], 'channel_id') !== $channelIds
        || array_column($result['rows'], 'net_paid_cents') !== [10025, 6900]
        || $result['totals'] !== CrossChannelPayoutFixture::TOTALS
        || $db->table('payouts')->count() !== 7
        || $db->table('ledger_attributions')->count() !== 8) {
        throw new RuntimeException('MySQL payout grouping, ledger evidence or source counts did not match the SQLite fixture.');
    }
    echo "MySQL cross-channel payout report: totals, scope and no writes verified.\n";
} finally {
    $db->rollBack();
}
