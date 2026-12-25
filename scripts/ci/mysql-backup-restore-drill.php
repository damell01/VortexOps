<?php

use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;

$root = dirname(__DIR__, 2);
$expected = [
    'GITHUB_ACTIONS' => 'true', 'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
    'DB_DATABASE' => 'vortex_backup_source_ci', 'DB_USERNAME' => 'restore_fixture', 'DB_PASSWORD' => 'fixture-only',
    'DB_URL' => '', 'DB_SOCKET' => '', 'BACKUP_MIRROR_PATH' => '',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync',
];
foreach ($expected as $key => $value) {
    if (getenv($key) !== $value) {
        throw new RuntimeException('Refusing to run backup/restore outside its dedicated CI services.');
    }
}
if (is_file($root.'/bootstrap/cache/config.php')) {
    throw new RuntimeException('Config cache is not allowed during the restore drill.');
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
$source = $app['db']->connection();
$c = $source->getConfig();
if (! $app->environment('testing') || $source->getName() !== 'mysql'
    || $c['driver'] !== 'mysql' || $c['host'] !== '127.0.0.1'
    || (int) $c['port'] !== 3306 || $c['database'] !== 'vortex_backup_source_ci'
    || $c['username'] !== 'restore_fixture' || $c['password'] !== 'fixture-only'
    || ! empty($c['url']) || ! empty($c['unix_socket']) || isset($c['read']) || isset($c['write'])
    || config('cache.default') !== 'array' || config('session.driver') !== 'array'
    || config('mail.default') !== 'array' || config('queue.default') !== 'sync') {
    throw new RuntimeException('Laravel did not resolve the isolated CI source.');
}

$target = new PDO(
    'mysql:host=127.0.0.1;port=3307;dbname=vortex_restore_target_ci;charset=utf8mb4',
    'restore_fixture',
    'fixture-only',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$identity = 'SELECT DATABASE() AS db, VERSION() AS version, @@server_uuid AS uuid, CURRENT_USER() AS account';
$sourceId = $source->selectOne($identity);
$targetId = $target->query($identity)->fetch(PDO::FETCH_OBJ);
$count = 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()';
if ($sourceId->db !== 'vortex_backup_source_ci' || $targetId->db !== 'vortex_restore_target_ci'
    || $sourceId->uuid === $targetId->uuid
    || ! str_starts_with($sourceId->version, '8.4.') || ! str_starts_with($targetId->version, '8.4.')
    || ! str_starts_with($sourceId->account, 'restore_fixture@') || ! str_starts_with($targetId->account, 'restore_fixture@')
    || (int) $source->getPdo()->query($count)->fetchColumn() !== 0 || (int) $target->query($count)->fetchColumn() !== 0) {
    throw new RuntimeException('Expected two separate, empty MySQL 8.4 fixtures.');
}

Http::preventStrayRequests();
$output = new ConsoleOutput();
if ($kernel->call('migrate', ['--no-interaction' => true], $output) !== 0) {
    throw new RuntimeException('Synthetic source migrations failed.');
}
$probe = 'CI restore test channel';
$channel = App\Models\WhatnotChannel::create(['name' => $probe, 'status' => 'active']);
$source->table('whatnot_api_snapshots')->insert([
    'whatnot_channel_id' => $channel->id, 'resource' => 'orders',
    'payload_sha256' => hash('sha256', 'synthetic payload'), 'payload' => 'synthetic payload', 'fetched_at' => now(),
]);

$local = storage_path('app/backups');
$runnerTemp = getenv('RUNNER_TEMP');
if (! is_string($runnerTemp) || ! is_dir($runnerTemp) || ! str_starts_with($runnerTemp, '/')) {
    throw new RuntimeException('Runner scratch is unavailable.');
}
$mirror = rtrim($runnerTemp, '/').'/vortex-backup-mirror-'.bin2hex(random_bytes(8));
if ((glob($local.'/*') ?: []) !== []) {
    throw new RuntimeException('Expected empty backup scratch in the fresh checkout.');
}
config(['backup.mirror_path' => $mirror]);
if ($kernel->call('db:backup', ['--prune' => 0], $output) !== 0
    || $kernel->call('db:verify-backup', ['--verify-mirror' => true], $output) !== 0) {
    throw new RuntimeException('Backup or mirror integrity check failed.');
}
$dump = glob($mirror.'/*_vortex_backup_source_ci.sql.gz') ?: [];
if (count($dump) !== 1 || ! is_file($dump[0].'.sha256')) {
    throw new RuntimeException('Expected one verified SQL dump in the scratch mirror.');
}

// A copied dump with changed bytes and the original manifest must fail verification.
// Use a second scratch directory and never mutate the verified recovery copy.
$corruptMirror = $mirror.'-corrupt';
$corruptDump = $corruptMirror.'/'.basename($dump[0]);
$probeBytes = 'synthetic corruption probe';
if (! mkdir($corruptMirror, 0700)
    || ! copy($dump[0], $corruptDump)
    || ! copy($dump[0].'.sha256', $corruptDump.'.sha256')
    || file_put_contents($corruptDump, $probeBytes, FILE_APPEND | LOCK_EX) !== strlen($probeBytes)) {
    throw new RuntimeException('Could not prepare the disposable corruption probe.');
}
$probeOutput = new BufferedOutput();
try {
    config(['backup.mirror_path' => $corruptMirror]);
    $probeExit = $kernel->call('db:verify-backup', ['--verify-mirror' => true], $probeOutput);
} finally {
    config(['backup.mirror_path' => $mirror]);
}
if ($probeExit === 0 || ! str_contains($probeOutput->fetch(), 'Mirror backup integrity mismatch.')
    || (int) $target->query($count)->fetchColumn() !== 0
    || $kernel->call('db:verify-backup', ['--verify-mirror' => true], $output) !== 0) {
    throw new RuntimeException('Corruption did not fail closed before restore, or the clean mirror was no longer valid.');
}
$output->writeln('Corrupted synthetic mirror rejected; target remains empty and clean mirror verified.');

// Exercise the real restore command, never the application's source connection.
// The command reads the raw mysql config, not the PDO held above. Set only the
// already-identified empty target, verify the exact raw settings before invoking
// it, and restore the source settings even if the command throws.
$sourceConfig = config('database.connections.mysql');
$targetConfig = array_replace($sourceConfig, [
    'host' => '127.0.0.1', 'port' => '3307', 'database' => 'vortex_restore_target_ci',
    'username' => 'restore_fixture', 'password' => 'fixture-only',
    'url' => null, 'unix_socket' => '',
]);
unset($targetConfig['read'], $targetConfig['write']);
config(['database.connections.mysql' => $targetConfig]);
try {
    $resolved = config('database.connections.mysql');
    $currentTarget = $target->query($identity)->fetch(PDO::FETCH_OBJ);
    if (! $app->environment('testing') || config('database.default') !== 'mysql'
        || $resolved !== $targetConfig
        || $resolved['host'] !== '127.0.0.1' || (int) $resolved['port'] !== 3307
        || $resolved['database'] !== 'vortex_restore_target_ci'
        || $resolved['username'] !== 'restore_fixture' || $resolved['password'] !== 'fixture-only'
        || ! empty($resolved['url']) || ! empty($resolved['unix_socket'])
        || isset($resolved['read']) || isset($resolved['write'])
        || $currentTarget->uuid !== $targetId->uuid || $currentTarget->uuid === $sourceId->uuid
        || $currentTarget->db !== 'vortex_restore_target_ci'
        || (int) $target->query($count)->fetchColumn() !== 0) {
        throw new RuntimeException('Refusing db:restore unless the exact isolated CI target is empty.');
    }

    $rejected = new BufferedOutput();
    $exit = $kernel->call('db:restore', ['file' => $corruptDump, '--force' => true], $rejected);
    if ($exit === 0 || ! str_contains($rejected->fetch(), 'Restore refused: backup checksum mismatch.')
        || (int) $target->query($count)->fetchColumn() !== 0) {
        throw new RuntimeException('db:restore did not reject the corrupt mirror before writing to the target.');
    }
    $output->writeln('db:restore refused corrupt synthetic mirror; target remains empty.');

    $start = microtime(true);
    if ($kernel->call('db:restore', ['file' => $dump[0], '--force' => true], $output) !== 0) {
        throw new RuntimeException('db:restore could not import the verified mirror into the isolated target.');
    }
} finally {
    config(['database.connections.mysql' => $sourceConfig]);
}

$sourceMigrations = $source->getPdo()->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
$targetMigrations = $target->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
$savedChannel = $target->prepare('SELECT name FROM whatnot_channels WHERE id = ?');
$savedChannel->execute([$channel->id]);
if ($sourceMigrations === [] || $targetMigrations !== $sourceMigrations || $savedChannel->fetchColumn() !== $probe
    || (int) $target->query('SELECT COUNT(*) FROM whatnot_api_snapshots')->fetchColumn() !== 0
    || $source->table('whatnot_api_snapshots')->where('whatnot_channel_id', $channel->id)->count() !== 1
    || ($source->getPdo()->query($identity)->fetch(PDO::FETCH_OBJ)->uuid !== $sourceId->uuid)) {
    throw new RuntimeException('Target migration evidence, restored data or source isolation did not match.');
}
printf("Isolated MySQL restore passed: %d migrations, sample data restored, raw snapshot rows intentionally excluded, %.2fs import.\n",
    count($targetMigrations), microtime(true) - $start);
