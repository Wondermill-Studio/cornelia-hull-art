<?php

namespace Tests\Support\Database;

use App\Database\RetryingMariaDbConnector;
use PDO;
use PDOException;
use RuntimeException;

/**
 * The application's MariaDB connector with the host's refusal put in front
 * of the real connect, for tests (docs/host-matched-database.md).
 *
 * The refusal is the exception PDO throws on the host when too many
 * connections were opened in the last second: "SQLSTATE[HY000] [2002]
 * Operation not permitted". Either the next N attempts on one connection
 * are refused (refuseNext), or, across processes, every attempt beyond a
 * number in the trailing second (limitPerSecond), which is how the host
 * behaves. Every attempt, refusal and wait is recorded; waits can be
 * recorded without being slept (fakeSleep).
 *
 * Install it with $this->app->instance('db.connector.mariadb', $connector).
 */
class RefusingMariaDbConnector extends RetryingMariaDbConnector
{
    /** Connection attempts that reached the (pretend) network. */
    public int $attempts = 0;

    /** @var list<int> Every wait the retry asked for, in microseconds. */
    public array $pauses = [];

    /** @var list<PDOException> Every refusal thrown, in order. */
    public array $refusals = [];

    /** Record waits without sleeping them. */
    public bool $fakeSleep = false;

    private int $refuseNext = 0;

    private ?string $refuseOn = null;

    private ?int $perSecond = null;

    private ?string $windowFile = null;

    private ?string $connecting = null;

    /** The exception PDO throws when the host refuses a new connection. */
    public static function refusal(): PDOException
    {
        $refusal = new PDOException('SQLSTATE[HY000] [2002] Operation not permitted', 2002);
        $refusal->errorInfo = ['HY000', 2002, 'Operation not permitted'];

        return $refusal;
    }

    /** Refuse the next $count attempts to establish the named connection. */
    public function refuseNext(int $count, string $connection): static
    {
        $this->refuseNext = $count;
        $this->refuseOn = $connection;

        return $this;
    }

    /**
     * Refuse any attempt, from any process sharing the file, when $max
     * attempts were accepted in the trailing second.
     */
    public function limitPerSecond(int $max, string $windowFile): static
    {
        $this->perSecond = $max;
        $this->windowFile = $windowFile;

        return $this;
    }

    public function refusalsLeft(): int
    {
        return $this->refuseNext;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return PDO
     */
    public function connect(array $config)
    {
        $this->connecting = is_string($config['name'] ?? null) ? $config['name'] : null;

        try {
            return parent::connect($config);
        } finally {
            $this->connecting = null;
        }
    }

    /**
     * @param  string  $dsn
     * @param  string|null  $username
     * @param  string|null  $password
     * @param  array<int, mixed>  $options
     * @return PDO
     */
    protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
    {
        $this->attempts++;

        if ($this->refuseNext > 0 && $this->connecting === $this->refuseOn) {
            $this->refuseNext--;

            throw $this->refuse();
        }

        if ($this->perSecond !== null && ! $this->admittedByWindow()) {
            throw $this->refuse();
        }

        return parent::createPdoConnection($dsn, $username, $password, $options);
    }

    protected function pause(int $microseconds): void
    {
        $this->pauses[] = $microseconds;

        if (! $this->fakeSleep) {
            parent::pause($microseconds);
        }
    }

    private function refuse(): PDOException
    {
        return $this->refusals[] = self::refusal();
    }

    /** A sliding window of one second, shared through a locked file. */
    private function admittedByWindow(): bool
    {
        $handle = fopen((string) $this->windowFile, 'c+');

        if ($handle === false || ! flock($handle, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the connection window file.');
        }

        try {
            $now = microtime(true);
            $accepted = json_decode((string) stream_get_contents($handle), true) ?: [];
            $accepted = array_values(array_filter($accepted, fn (float|int $at): bool => $at > $now - 1.0));

            $admitted = count($accepted) < $this->perSecond;

            if ($admitted) {
                $accepted[] = $now;
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($accepted));

            return $admitted;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
