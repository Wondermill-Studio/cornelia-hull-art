<?php

namespace Tests\Support\Shop;

use Symfony\Component\Process\Process;

/**
 * Several separate PHP processes doing one thing each to the shop at the
 * same instant (tests/Support/Shop/parallel-worker.php), for tests that
 * commit their data (CommitsItsData). Taken out of ParallelProcessesTest,
 * where the independent review of work packages 1 and 2 wrote it, so that
 * the tests of the studio's order actions can use it too.
 */
trait RunsAtOnce
{
    /**
     * Run the given actions in as many processes, all released together.
     *
     * @param  list<array{0: string, 1: array<string, mixed>}>  $jobs
     * @param  array<string, string>  $environment  What a worker's environment differs in: the cache in the database, as on the site, where the usual array store is each process's own.
     * @return list<array<string, mixed>>
     */
    protected function atOnce(array $jobs, array $environment = []): array
    {
        $startAt = microtime(true) + 2.0;
        $processes = [];

        foreach ($jobs as [$action, $arguments]) {
            $process = new Process(
                [PHP_BINARY, base_path('tests/Support/Shop/parallel-worker.php'), sprintf('%.6F', $startAt), $action, json_encode($arguments, JSON_THROW_ON_ERROR)],
                base_path(),
                [
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'cornelia_test', 'DB_URL' => '',
                    'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array',
                    'SHOP_GATEWAY' => 'fake', 'APP_URL' => 'https://shop.example.test', 'LOG_CHANNEL' => 'null',
                    'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false',
                    ...$environment,
                ],
            );
            $process->setTimeout(90);
            $process->start();
            $processes[] = $process;
        }

        $results = [];

        foreach ($processes as $process) {
            $process->wait();
            $out = trim($process->getOutput());
            $this->assertSame(0, $process->getExitCode(), 'A worker died: '.$process->getErrorOutput().$out);
            $results[] = json_decode($out, true, 16, JSON_THROW_ON_ERROR);
        }

        // They did start together, or the test showed nothing.
        $began = array_column($results, 'began');
        $this->assertLessThan(0.25, max($began) - min($began), 'The workers did not start together.');

        return $results;
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    protected function assertNoErrors(array $results): void
    {
        $errors = array_values(array_filter($results, fn (array $result): bool => isset($result['error'])));

        $this->assertSame([], $errors, 'A process failed: '.json_encode($errors));
    }
}
