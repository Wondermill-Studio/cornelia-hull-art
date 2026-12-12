<?php

namespace Tests\Feature\Database;

use App\Database\RetryingMariaDbConnector;
use Illuminate\Database\Connection;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Tests\Support\Database\RefusingMariaDbConnector;
use Tests\TestCase;

/**
 * The retry when the database host refuses a new connection for a moment
 * (App\Database\RetryingMariaDbConnector,
 * docs/host-matched-database.md#connection-retry), with the refusal
 * injected in front of the real connect (RefusingMariaDbConnector).
 *
 * Everything runs on a second connection, `retry_probe`, made like the
 * default one, so the default connection and its transactions are left
 * alone. Nothing here writes to the database. Runs on the development
 * server and, with `make hostdb-test`, on the host-matched one.
 */
class ConnectRetryTest extends TestCase
{
    private const PROBE = 'retry_probe';

    private RefusingMariaDbConnector $connector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useProbe(['budget_ms' => 2000, 'base_ms' => 50, 'max_delay_ms' => 1000]);

        $this->connector = new RefusingMariaDbConnector;
        $this->app->instance('db.connector.mariadb', $this->connector);

        $this->beforeApplicationDestroyed(fn () => DB::purge(self::PROBE));
    }

    public function test_the_application_connects_to_mariadb_through_the_retrying_connector(): void
    {
        $this->app->forgetInstance('db.connector.mariadb');

        $this->assertInstanceOf(RetryingMariaDbConnector::class, $this->app->make('db.connector.mariadb'));
        $this->assertSame(2000, config('database.connections.mariadb.connect_retry.budget_ms'));
    }

    public function test_a_refused_connection_is_retried_and_then_connects(): void
    {
        $log = Log::spy();
        $this->connector->fakeSleep = true;
        $this->connector->refuseNext(3, self::PROBE);

        $this->assertSame(1, (int) $this->probe()->selectOne('SELECT 1 AS one')->one);

        $this->assertSame(4, $this->connector->attempts);
        $this->assertCount(3, $this->connector->pauses);
        $this->assertSame(0, $this->connector->refusalsLeft());

        $log->shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context): bool {
            $this->assertSame(['connection' => self::PROBE, 'attempts' => 4, 'outcome' => 'connected'], array_intersect_key($context, array_flip(['connection', 'attempts', 'outcome'])));
            $this->assertSame(['connection', 'attempts', 'waited_ms', 'elapsed_ms', 'outcome'], array_keys($context));
            $this->assertStringNotContainsString((string) config('database.connections.mariadb.password'), $message.json_encode($context));

            return true;
        });
    }

    public function test_it_gives_up_within_the_budget_and_rethrows_the_first_refusal(): void
    {
        $log = Log::spy();
        $this->useProbe(['budget_ms' => 400, 'base_ms' => 20, 'max_delay_ms' => 100]);
        $this->connector->refuseNext(PHP_INT_MAX, self::PROBE);

        $started = microtime(true);

        try {
            $this->probe()->getPdo();
            $this->fail('A connection refused every time was established.');
        } catch (PDOException $thrown) {
            $took = microtime(true) - $started;

            $this->assertSame($this->connector->refusals[0], $thrown, 'The first refusal, as it was, not a copy or a wrapper.');
            $this->assertSame('SQLSTATE[HY000] [2002] Operation not permitted', $thrown->getMessage());
        }

        $this->assertGreaterThanOrEqual(0.4, $took);
        $this->assertLessThan(0.7, $took, 'It went on past its budget.');
        $this->assertGreaterThanOrEqual(4, $this->connector->attempts);
        $this->assertSame($this->connector->attempts, count($this->connector->refusals));
        $this->assertSame($this->connector->attempts - 1, count($this->connector->pauses));

        $log->shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $context['outcome'] === 'gave up' && $context['attempts'] === $this->connector->attempts,
        );
    }

    public function test_a_budget_of_zero_turns_the_retry_off(): void
    {
        $log = Log::spy();
        $this->useProbe(['budget_ms' => 0]);
        $this->connector->refuseNext(1, self::PROBE);

        try {
            $this->probe()->getPdo();
            $this->fail('The refusal was not thrown.');
        } catch (PDOException $thrown) {
            $this->assertSame($this->connector->refusals[0], $thrown);
        }

        $this->assertSame(1, $this->connector->attempts);
        $this->assertSame([], $this->connector->pauses);
        $log->shouldNotHaveReceived('warning');
    }

    public function test_a_wrong_password_is_not_retried(): void
    {
        $log = Log::spy();
        $this->useProbe(['budget_ms' => 2000], ['password' => 'not-the-password']);

        try {
            $this->probe()->getPdo();
            $this->fail('Connected with a wrong password.');
        } catch (PDOException $thrown) {
            $this->assertSame(1045, $thrown->errorInfo[1] ?? null);
        }

        // Laravel's own connector tries a second time, at once, for errors
        // it counts as a lost connection, and "Access denied" is one of
        // them; this retry adds nothing to that: no wait, no third try.
        $this->assertSame(2, $this->connector->attempts);
        $this->assertSame([], $this->connector->pauses);
        $log->shouldNotHaveReceived('warning');
    }

    public function test_an_unknown_host_is_not_retried(): void
    {
        $log = Log::spy();
        $this->useProbe(['budget_ms' => 2000], ['host' => 'no-such-host.invalid']);

        try {
            $this->probe()->getPdo();
            $this->fail('Connected to a host that does not exist.');
        } catch (PDOException $thrown) {
            $this->assertSame(2002, $thrown->errorInfo[1] ?? null);
            $this->assertStringContainsString('getaddrinfo', $thrown->getMessage());
        }

        // Laravel's second try, as above: a failed name lookup is also
        // on its list.
        $this->assertSame(2, $this->connector->attempts);
        $this->assertSame([], $this->connector->pauses);
        $log->shouldNotHaveReceived('warning');
    }

    public function test_a_lost_connection_outside_a_transaction_reconnects_through_the_retry(): void
    {
        $log = Log::spy();
        $this->connector->fakeSleep = true;
        $probe = $this->probe();
        $before = $this->connectionId($probe);

        $this->kill($before);
        $this->connector->refuseNext(2, self::PROBE);
        $attempts = $this->connector->attempts;

        // Laravel finds the connection lost, reconnects (through the
        // connector: refused twice, then connected) and runs the query again.
        $after = $this->connectionId($probe);

        $this->assertNotSame($before, $after);
        $this->assertSame(3, $this->connector->attempts - $attempts);
        $this->assertCount(2, $this->connector->pauses);
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['outcome'] === 'connected');
    }

    public function test_a_query_inside_a_transaction_after_a_lost_connection_is_not_retried(): void
    {
        $log = Log::spy();
        $this->connector->fakeSleep = true;
        $probe = $this->probe();
        $probe->beginTransaction();
        $id = $this->connectionId($probe);

        $this->kill($id);
        $this->connector->refuseNext(2, self::PROBE);
        $attempts = $this->connector->attempts;

        try {
            $probe->select('SELECT 1');
            $this->fail('A query on a lost connection inside a transaction succeeded.');
        } catch (QueryException $lost) {
            $this->assertTrue((new LostConnectionDetector)->causedByLostConnection($lost->getPrevious() ?? $lost), $lost->getMessage());
        }

        // Not reconnected, not retried: no attempt to connect, no wait.
        $this->assertSame($attempts, $this->connector->attempts);
        $this->assertSame(2, $this->connector->refusalsLeft());
        $this->assertSame([], $this->connector->pauses);
        $log->shouldNotHaveReceived('warning');

        try {
            $probe->rollBack();
        } catch (PDOException) {
            // PDO's own rollback has no connection to send it on.
        }

        $this->assertSame(0, $probe->transactionLevel());
    }

    /**
     * Full jitter: each wait is a random time between none and a ceiling
     * that doubles from base_ms up to max_delay_ms, so connections refused
     * at the same moment come back spread out.
     */
    public function test_the_waits_are_jittered_and_spread(): void
    {
        $this->connector->fakeSleep = true;
        $rounds = 100;
        $retries = 7;

        for ($round = 0; $round < $rounds; $round++) {
            DB::purge(self::PROBE);
            $this->connector->refuseNext($retries, self::PROBE);
            $this->probe()->getPdo();
        }

        $this->assertCount($rounds * $retries, $this->connector->pauses);
        $byRetry = [];

        foreach (array_chunk($this->connector->pauses, $retries) as $pauses) {
            foreach ($pauses as $k => $pause) {
                $byRetry[$k][] = $pause;
            }
        }

        foreach ($byRetry as $k => $pauses) {
            $ceiling = min(1000, 50 * 2 ** $k) * 1000;

            $this->assertLessThanOrEqual($ceiling, max($pauses), "Retry {$k} waited past its ceiling.");
            $this->assertGreaterThanOrEqual(0, min($pauses));
        }

        // The first wait of 100 connections refused together.
        $first = $byRetry[0];
        $this->assertGreaterThanOrEqual(90, count(array_unique($first)), 'The first waits should almost all differ.');
        $this->assertLessThan(5_000, min($first));
        $this->assertGreaterThan(45_000, max($first));
        $mean = array_sum($first) / count($first);
        $this->assertGreaterThan(17_500, $mean);
        $this->assertLessThan(32_500, $mean);

        // The later ceilings stop at max_delay_ms.
        $this->assertGreaterThan(500_000, max($byRetry[6]));
    }

    /**
     * @param  array<string, int>  $retry
     * @param  array<string, mixed>  $overrides
     */
    private function useProbe(array $retry, array $overrides = []): void
    {
        DB::purge(self::PROBE);

        config(['database.connections.'.self::PROBE => [
            ...config('database.connections.mariadb'),
            ...$overrides,
            'connect_retry' => $retry,
        ]]);
    }

    private function probe(): Connection
    {
        return DB::connection(self::PROBE);
    }

    private function connectionId(Connection $connection): int
    {
        return (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
    }

    /** Close a connection from the server's side, as its idle timeout does. */
    private function kill(int $id): void
    {
        DB::connection()->statement('KILL CONNECTION '.$id);
        usleep(100_000);
    }
}
