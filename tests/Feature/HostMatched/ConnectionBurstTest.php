<?php

namespace Tests\Feature\HostMatched;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Thirty PHP processes opening a connection at the same instant, against a
 * limit of 20 new connections a second like the host's
 * (docs/host-matched-database.md#connection-retry): without the retry the
 * ones over the limit fail; with it, all connect.
 *
 * The limit is not the host's own mechanism, which could not be reproduced
 * here, but the test connector's (RefusingMariaDbConnector::limitPerSecond):
 * a one-second sliding window shared by the processes through a locked
 * file, which throws the host's exact error before the real connect. The
 * connections themselves are real.
 *
 * Runs only with `make hostdb-test` (HOST_MATCHED_DB=1), so that its burst
 * of connections never lands on the development server.
 */
#[Group('host-db')]
class ConnectionBurstTest extends TestCase
{
    private const PROCESSES = 30;

    private const LIMIT = 20;

    protected function setUp(): void
    {
        if (getenv('HOST_MATCHED_DB') !== '1') {
            $this->markTestSkipped('Only against the host-matched MariaDB: make hostdb-test.');
        }

        parent::setUp();

        $this->assertSame(3307, (int) config('database.connections.mariadb.port'));
        $this->assertSame('cornelia_test', DB::connection()->getDatabaseName());
    }

    public function test_a_burst_over_the_limit_fails_without_the_retry_and_connects_with_it(): void
    {
        $without = $this->burst(0);
        $refused = array_filter($without, fn (array $result): bool => isset($result['error']));

        // Ten, if all thirty arrive within the second; fewer if they are
        // spread over more than a second (a slow machine).
        $this->assertNotEmpty($refused, json_encode($without, JSON_THROW_ON_ERROR));
        $this->assertLessThanOrEqual(self::PROCESSES - self::LIMIT, count($refused));

        foreach ($refused as $result) {
            $this->assertSame('SQLSTATE[HY000] [2002] Operation not permitted', $result['message']);
            $this->assertSame(1, $result['attempts']);
        }

        // Let the window empty before the second burst.
        usleep(1_200_000);

        $with = $this->burst(2000);
        $errors = array_filter($with, fn (array $result): bool => isset($result['error']));

        $this->assertSame([], $errors, json_encode($with, JSON_THROW_ON_ERROR));

        $retried = array_filter($with, fn (array $result): bool => $result['attempts'] > 1);
        $slowest = max([0.0, ...array_column($with, 'took')]);

        $this->assertNotEmpty($retried);
        $this->assertLessThanOrEqual(self::PROCESSES - self::LIMIT, count($retried));
        $this->assertLessThan(2.5, $slowest);

        fwrite(STDERR, sprintf(
            "\n  Connection burst: %d processes, limit %d a second. Without retry: %d refused (slowest %.3f s). With retry: all connected; %d retried, %d attempts in all, slowest %.3f s, longest wait %.3f s.\n",
            self::PROCESSES, self::LIMIT, count($refused), max([0.0, ...array_column($without, 'took')]), count($retried),
            array_sum(array_column($with, 'attempts')), $slowest, max([0.0, ...array_column($with, 'waited')]),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function burst(int $budgetMs): array
    {
        $window = storage_path('framework/testing/connect-window-'.bin2hex(random_bytes(6)).'.json');
        File::ensureDirectoryExists(dirname($window));
        $startAt = microtime(true) + 4.0;
        $processes = [];

        for ($i = 0; $i < self::PROCESSES; $i++) {
            $process = new Process(
                [PHP_BINARY, base_path('tests/Support/Database/connect-burst-worker.php'), sprintf('%.6F', $startAt), (string) $budgetMs, $window, (string) self::LIMIT],
                base_path(),
                ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'cornelia_test', 'DB_URL' => '', 'LOG_CHANNEL' => 'null',
                    'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array'],
            );
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $results = [];

        foreach ($processes as $process) {
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), 'A worker died: '.$process->getErrorOutput().$process->getOutput());
            $results[] = json_decode(trim($process->getOutput()), true, 8, JSON_THROW_ON_ERROR);
        }

        File::delete($window);

        $began = array_column($results, 'began');
        $this->assertLessThan(0.25, max($began) - min($began), 'The workers did not start together.');

        return $results;
    }
}
