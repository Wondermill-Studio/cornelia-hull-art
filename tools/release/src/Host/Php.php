<?php

declare(strict_types=1);

namespace Release\Host;

use RuntimeException;

/**
 * Runs a release's artisan with the PHP named by its full path (plain
 * `php` on the host follows whatever version the control panel selects)
 * and the target's shared storage. Through proc_open, which the host
 * allows; exec(), system() and the shell functions are disabled there.
 */
final readonly class Php
{
    public function __construct(public string $binary, public int $timeout = 300) {}

    /**
     * @param  list<string>  $arguments
     * @return string what it printed
     */
    public function artisan(Layout $layout, string $release, array $arguments): string
    {
        $result = $this->run($layout, $release, $arguments);

        if ($result['exit'] !== 0) {
            throw new RuntimeException(sprintf("artisan %s failed (exit %d):\n%s", $arguments[0] ?? '', $result['exit'], trim($result['errors']."\n".$result['output'])));
        }

        return $result['output'];
    }

    /**
     * Runs artisan and returns what happened, whatever its exit code.
     *
     * @param  list<string>  $arguments
     * @return array{exit: int, output: string, errors: string}
     */
    public function run(Layout $layout, string $release, array $arguments): array
    {
        $directory = $layout->release($release);
        $environment = [
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
            'HOME' => (string) (getenv('HOME') ?: '/tmp'),
            'LARAVEL_STORAGE_PATH' => $layout->storage(),
        ];

        $process = proc_open([$this->binary, $directory.'/artisan', ...$arguments, '--no-interaction'], [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, $directory, $environment);

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start '.$this->binary.'.');
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $errors = '';
        $deadline = microtime(true) + $this->timeout;

        do {
            $output .= (string) stream_get_contents($pipes[1]);
            $errors .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($process);

            if ($status['running'] && microtime(true) > $deadline) {
                proc_terminate($process, 9);

                throw new RuntimeException(sprintf('artisan %s ran past %d seconds and was stopped.', $arguments[0] ?? '', $this->timeout));
            }

            if ($status['running']) {
                usleep(50_000);
            }
        } while ($status['running']);

        $output .= (string) stream_get_contents($pipes[1]);
        $errors .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return ['exit' => $status['exitcode'], 'output' => $output, 'errors' => $errors];
    }
}
