<?php

/*
 * Not a test and not application code: one separate PHP process that
 * opens one database connection at an agreed instant, through the
 * application's connector with the host's limit on new connections put in
 * front of it (RefusingMariaDbConnector::limitPerSecond), and reports how
 * it went (tests/Feature/HostMatched/ConnectionBurstTest.php).
 *
 *     php connect-burst-worker.php <start at, unix seconds> <retry budget ms> <window file> <limit a second>
 *
 * It refuses to run anywhere but the test database.
 */

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\RefusingMariaDbConnector;

$root = dirname(__DIR__, 3);

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

if (! $app->environment('testing') || config('database.connections.mariadb.database') !== 'cornelia_test') {
    fwrite(STDERR, 'The burst worker runs only against the test database.');
    exit(9);
}

[, $startAt, $budget, $windowFile, $limit] = $argv + [null, '0', '0', '', '20'];

// Warm before the starting gun, so that the burst is the connecting and
// little else: one connection through the ordinary connector, closed again.
DB::selectOne('SELECT 1');
DB::purge();

config(['database.connections.mariadb.connect_retry.budget_ms' => (int) $budget]);

$connector = (new RefusingMariaDbConnector)->limitPerSecond((int) $limit, (string) $windowFile);
$app->instance('db.connector.mariadb', $connector);
DB::purge();

$wait = (float) $startAt - microtime(true);

if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

$began = microtime(true);

try {
    $result = ['connection' => (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id];
} catch (Throwable $error) {
    $cause = $error->getPrevious() ?? $error;
    $result = ['error' => $cause::class, 'message' => mb_substr($cause->getMessage(), 0, 200)];
}

$result += [
    'began' => $began,
    'took' => round(microtime(true) - $began, 3),
    'attempts' => $connector->attempts,
    'waited' => round(array_sum($connector->pauses) / 1_000_000, 3),
];

echo json_encode($result, JSON_THROW_ON_ERROR);
