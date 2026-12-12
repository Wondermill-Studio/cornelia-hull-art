<?php

declare(strict_types=1);

namespace Release\Deploy;

use Closure;
use Release\Helper\Bundler;
use Release\Remote\Main;
use Release\Transport\Transport;
use RuntimeException;

/**
 * The local side of an operation: builds the helper, sends it to the
 * target's incoming/ folder, and runs its commands there by PHP's full
 * path, naming the digest it built so that the helper refuses to run if
 * the copy differs. Files sent are checked on the target by their
 * SHA-256 before anything uses them.
 */
final class Client
{
    private ?string $helper = null;

    private ?string $digest = null;

    /** @param Closure(string): void $say */
    public function __construct(
        public readonly TargetConfig $config,
        private readonly Transport $transport,
        private readonly string $toolRoot,
        private readonly Closure $say,
    ) {}

    public function incoming(): string
    {
        return $this->config->root.'/incoming';
    }

    /** @return array{path: string, sha256: string} */
    public function sendHelper(): array
    {
        if ($this->helper !== null && $this->digest !== null) {
            return ['path' => $this->helper, 'sha256' => $this->digest];
        }

        $local = tempnam(sys_get_temp_dir(), 'release-helper-');

        if ($local === false) {
            throw new RuntimeException('Cannot make a temporary file.');
        }

        try {
            $digest = (new Bundler($this->toolRoot))->write($local);
            $made = $this->transport->run(['mkdir', '-p', '-m', '0700', $this->incoming()]);

            if (! $made->succeeded()) {
                throw new RuntimeException('Cannot make '.$this->incoming().' on the target: '.trim($made->errors));
            }

            // Its own name for each run of the tool, so that one finishing never removes another's.
            $remote = $this->incoming().'/helper-'.$digest.'-'.bin2hex(random_bytes(4)).'.php';
            $this->transport->upload($local, $remote);
        } finally {
            @unlink($local);
        }

        ($this->say)('helper '.substr($digest, 0, 12).'… sent to '.$this->transport->describe());

        $this->helper = $remote;
        $this->digest = $digest;

        return ['path' => $remote, 'sha256' => $digest];
    }

    /**
     * Runs a helper command. Throws when the helper could not answer;
     * otherwise returns its answer, refusals included (ok false).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function call(string $command, array $params = [], float $timeout = 3600): array
    {
        $helper = $this->sendHelper();
        $payload = base64_encode(json_encode(['target' => $this->config->forHelper()] + $params, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $result = $this->transport->run([$this->config->php, $helper['path'], $helper['sha256'], $command, $payload], null, fn (string $line) => ($this->say)('  '.$line), $timeout);

        foreach (array_reverse(explode("\n", trim($result->output))) as $line) {
            if (str_starts_with($line, Main::RESULT_PREFIX)) {
                $answer = json_decode(substr($line, strlen(Main::RESULT_PREFIX)), true);

                if (is_array($answer)) {
                    return $answer;
                }
            }
        }

        throw new RuntimeException(sprintf('The helper gave no answer (exit %d)%s', $result->exit, trim($result->errors) === '' ? '.' : ': '.trim($result->errors)));
    }

    /**
     * Sends a local file to incoming/ and checks it arrived whole.
     *
     * @return string its name in incoming/
     */
    public function send(string $local, string $name): string
    {
        $this->sendHelper();
        ($this->say)('sending '.$name.' ('.number_format((int) filesize($local)).' bytes)');
        $this->transport->upload($local, $this->incoming().'/'.$name);
        $answer = $this->call('digest', ['name' => $name]);
        $expected = hash_file('sha256', $local);

        if (($answer['sha256'] ?? null) !== $expected) {
            throw new RuntimeException($name.' did not arrive intact (SHA-256 '.var_export($answer['sha256'] ?? null, true).', not '.$expected.').');
        }

        return $name;
    }

    public function fetch(string $remote, string $local): void
    {
        $this->transport->download($remote, $local);
    }

    /** Removes the helper sent for this operation (best effort). */
    public function finish(): void
    {
        if ($this->helper !== null) {
            $this->transport->run(['rm', '-f', $this->helper]);
            $this->helper = null;
            $this->digest = null;
        }
    }
}
