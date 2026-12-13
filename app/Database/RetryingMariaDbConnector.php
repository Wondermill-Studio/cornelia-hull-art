<?php

namespace App\Database;

use Illuminate\Database\Connectors\MariaDbConnector;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
use Throwable;

/**
 * Laravel's MariaDB connector, plus a short, bounded retry when the
 * database host refuses to open a connection because too many were opened
 * in the last second (docs/host-matched-database.md#connection-retry).
 *
 * On the Hostinger account about 20 new connections a second are allowed
 * for the whole account; beyond that connecting fails at once with
 * "SQLSTATE[HY000] [2002] Operation not permitted", and a second later it
 * is accepted again. Only that error is retried, and only while a
 * connection is being established: a statement is never retried here.
 * Laravel establishes connections lazily, also when it reconnects after a
 * lost connection outside a transaction, so that reconnect is covered too;
 * inside a transaction Laravel never reconnects, so nothing is.
 *
 * The waits grow exponentially with full jitter (each a random time between
 * zero and the current ceiling), so that requests refused together do not
 * all come back together, and stop when the budget from the first refusal
 * is spent. Then the first refusal is rethrown as it was.
 *
 * Settings: the connection's `connect_retry` (config/database.php).
 */
class RetryingMariaDbConnector extends MariaDbConnector
{
    /**
     * Create a new PDO connection, retrying while the host refuses it.
     *
     * Where nothing is refused this is the parent's call and a try block.
     *
     * @param  string  $dsn
     * @param  array<string, mixed>  $config
     * @param  array<int, mixed>  $options
     * @return PDO
     */
    public function createConnection($dsn, array $config, array $options)
    {
        try {
            return parent::createConnection($dsn, $config, $options);
        } catch (PDOException $refused) {
            if (! self::refusedForTooManyConnections($refused)) {
                throw $refused;
            }

            return $this->retryRefusedConnection($dsn, $config, $options, $refused);
        }
    }

    /**
     * Whether the error is the host's refusal to open another connection:
     * SQLSTATE HY000, driver code 2002, "Operation not permitted", exactly.
     */
    public static function refusedForTooManyConnections(Throwable $e): bool
    {
        if (! $e instanceof PDOException) {
            return false;
        }

        $info = $e->errorInfo;

        if (is_array($info) && count($info) >= 3) {
            return $info[0] === 'HY000' && (int) $info[1] === 2002 && $info[2] === 'Operation not permitted';
        }

        return $e->getMessage() === 'SQLSTATE[HY000] [2002] Operation not permitted';
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<int, mixed>  $options
     */
    private function retryRefusedConnection(string $dsn, array $config, array $options, PDOException $firstRefusal): PDO
    {
        /** @var array{budget_ms?: int|string|null, base_ms?: int|string|null, max_delay_ms?: int|string|null} $settings */
        $settings = is_array($config['connect_retry'] ?? null) ? $config['connect_retry'] : [];
        $budgetMicroseconds = max(0, (int) ($settings['budget_ms'] ?? 0)) * 1000;

        if ($budgetMicroseconds === 0) {
            throw $firstRefusal;
        }

        $baseMicroseconds = max(1, (int) ($settings['base_ms'] ?? 50)) * 1000;
        $maxDelayMicroseconds = max($baseMicroseconds, max(1, (int) ($settings['max_delay_ms'] ?? 1000)) * 1000);

        $started = (int) hrtime(true);
        $attempts = 1;
        $waited = 0;

        while (true) {
            $remaining = $budgetMicroseconds - intdiv((int) hrtime(true) - $started, 1000);

            if ($remaining <= 0) {
                $this->report($config, $attempts, $waited, $started, 'gave up');

                throw $firstRefusal;
            }

            $ceiling = min($maxDelayMicroseconds, $baseMicroseconds * 2 ** min($attempts - 1, 20));
            $delay = min($remaining, $this->randomDelay($ceiling));

            $this->pause($delay);
            $waited += $delay;
            $attempts++;

            try {
                $connection = parent::createConnection($dsn, $config, $options);
            } catch (PDOException $e) {
                if (self::refusedForTooManyConnections($e)) {
                    continue;
                }

                $this->report($config, $attempts, $waited, $started, 'failed otherwise');

                throw $e;
            }

            $this->report($config, $attempts, $waited, $started, 'connected');

            return $connection;
        }
    }

    /**
     * One warning for a connection that needed retries. No credentials:
     * the connection's name, the counts and the outcome only.
     *
     * @param  array<string, mixed>  $config
     */
    private function report(array $config, int $attempts, int $waitedMicroseconds, int $started, string $outcome): void
    {
        Log::warning('The database host refused new connections for a moment (too many a second); retried.', [
            'connection' => $config['name'] ?? null,
            'attempts' => $attempts,
            'waited_ms' => intdiv($waitedMicroseconds, 1000),
            'elapsed_ms' => intdiv((int) hrtime(true) - $started, 1_000_000),
            'outcome' => $outcome,
        ]);
    }

    /**
     * Full jitter: a random wait between none and the ceiling.
     */
    protected function randomDelay(int $ceilingMicroseconds): int
    {
        return random_int(0, $ceilingMicroseconds);
    }

    protected function pause(int $microseconds): void
    {
        if ($microseconds > 0) {
            usleep($microseconds);
        }
    }
}
