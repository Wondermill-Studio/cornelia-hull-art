<?php

declare(strict_types=1);

namespace Release\Remote;

use PDO;
use PDOException;
use RuntimeException;

/**
 * The target's database, as the helper needs it: whether it is empty,
 * which migrations it has run, whose it is (site:mark-target's mark), and
 * a dump for a backup.
 *
 * Each question opens its own connection and closes it: the host closes a
 * connection idle for 20 seconds, and a deploy waits far longer than that
 * between questions. Opening one retries the host's refusal of new
 * connections (2002, about 20 a second for the whole account) for up to
 * two seconds with jittered waits, as the application does (D-286).
 *
 * MariaDB, as on the host, and SQLite, which Laravel also reads from the
 * same settings and the tests use.
 */
final class Database
{
    public const string MARKER_KEY = 'deployment.target';

    /** @param array<string, string> $env */
    public function __construct(private readonly array $env) {}

    public function driver(): string
    {
        return $this->env['DB_CONNECTION'] ?? 'mysql';
    }

    /** @return list<string> */
    public function tables(): array
    {
        $pdo = $this->connect();
        $query = $this->driver() === 'sqlite'
            ? "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
            : 'SHOW TABLES';

        $tables = self::column($pdo, $query);
        sort($tables);

        return $tables;
    }

    /** @return list<string> the migrations run, by name (the file name without .php) */
    public function applied(): array
    {
        if (! in_array('migrations', $this->tables(), true)) {
            return [];
        }

        return self::column($this->connect(), 'SELECT migration FROM migrations ORDER BY id');
    }

    /** @return list<string> */
    private static function column(PDO $pdo, string $query): array
    {
        $statement = $pdo->query($query);

        if ($statement === false) {
            throw new RuntimeException('The database did not answer: '.$query);
        }

        return array_values(array_map(fn (mixed $value) => is_scalar($value) ? (string) $value : '', $statement->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** The target the database is marked as belonging to, or null. */
    public function marker(): ?string
    {
        if (! in_array('settings', $this->tables(), true)) {
            return null;
        }

        $column = $this->driver() === 'sqlite' ? '"key"' : '`key`';
        $statement = $this->connect()->prepare('SELECT value FROM settings WHERE '.$column.' = ?');
        $statement->execute([self::MARKER_KEY]);
        $value = $statement->fetchColumn();
        $decoded = is_string($value) ? json_decode($value) : null;

        return is_string($decoded) ? $decoded : null;
    }

    /**
     * Writes a gzip-compressed dump to $to (a new file, mode 0600). On
     * MariaDB, mariadb-dump in one transaction, its password passed in a
     * file of mode 0600 beside the dump and never on its command line.
     */
    public function dump(string $to): void
    {
        if (file_exists($to)) {
            throw new RuntimeException('The dump\'s file already exists.');
        }

        touch($to);
        chmod($to, 0600);

        if ($this->driver() === 'sqlite') {
            $this->compress((string) ($this->env['DB_DATABASE'] ?? ''), $to);

            return;
        }

        $options = dirname($to).'/client-'.bin2hex(random_bytes(4)).'.cnf';
        $lines = ['[client]', 'user='.self::option($this->env['DB_USERNAME'] ?? ''), 'password='.self::option($this->env['DB_PASSWORD'] ?? '')];

        if (($this->env['DB_SOCKET'] ?? '') !== '') {
            $lines[] = 'socket='.self::option($this->env['DB_SOCKET']);
        } else {
            $lines[] = 'host='.self::option($this->env['DB_HOST'] ?? '127.0.0.1');
            $lines[] = 'port='.self::option($this->env['DB_PORT'] ?? '3306');
        }

        touch($options);
        chmod($options, 0600);
        file_put_contents($options, implode("\n", $lines)."\n");
        $log = $options.'.log';

        try {
            $process = proc_open([
                'mariadb-dump', '--defaults-extra-file='.$options, '--single-transaction', '--quick', '--routines', '--triggers',
                '--hex-blob', '--no-tablespaces', '--skip-dump-date', '--default-character-set=utf8mb4', (string) ($this->env['DB_DATABASE'] ?? ''),
            ], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $log, 'w']], $pipes, null, ['PATH' => '/usr/local/bin:/usr/bin:/bin']);

            if (! is_resource($process)) {
                throw new RuntimeException('Could not start mariadb-dump.');
            }

            $out = gzopen($to, 'wb6');

            if ($out === false) {
                throw new RuntimeException('Cannot write the dump.');
            }

            while (! feof($pipes[1])) {
                $chunk = fread($pipes[1], 1 << 16);

                if ($chunk === false) {
                    break;
                }

                if ($chunk !== '' && gzwrite($out, $chunk) === false) {
                    throw new RuntimeException('Could not write the dump.');
                }
            }

            gzclose($out);
            fclose($pipes[1]);
            $status = proc_close($process);
            $errors = (string) @file_get_contents($log);

            if ($status !== 0) {
                throw new RuntimeException('mariadb-dump failed (exit '.$status.'): '.substr(trim($errors), 0, 400));
            }
        } finally {
            @unlink($options);
            @unlink($log);
        }
    }

    private function compress(string $from, string $to): void
    {
        $in = @fopen($from, 'rb');
        $out = gzopen($to, 'wb6');

        if ($in === false || $out === false) {
            throw new RuntimeException('Cannot copy the database file.');
        }

        while (! feof($in)) {
            gzwrite($out, (string) fread($in, 1 << 16));
        }

        fclose($in);
        gzclose($out);
    }

    private static function option(string $value): string
    {
        if (preg_match('/[\r\n]/', $value) === 1) {
            throw new RuntimeException('A database setting holds a line break.');
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    private function connect(): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10];

        if ($this->driver() === 'sqlite') {
            return new PDO('sqlite:'.($this->env['DB_DATABASE'] ?? ''), null, null, $options);
        }

        if (! in_array($this->driver(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('The helper reads MariaDB or SQLite, not '.$this->driver().'.');
        }

        $dsn = ($this->env['DB_SOCKET'] ?? '') !== ''
            ? 'mysql:unix_socket='.$this->env['DB_SOCKET']
            : 'mysql:host='.($this->env['DB_HOST'] ?? '127.0.0.1').';port='.($this->env['DB_PORT'] ?? '3306');
        $dsn .= ';dbname='.($this->env['DB_DATABASE'] ?? '').';charset=utf8mb4';
        $deadline = microtime(true) + 2.0;
        $wait = 50_000;

        while (true) {
            try {
                return new PDO($dsn, $this->env['DB_USERNAME'] ?? '', $this->env['DB_PASSWORD'] ?? '', $options);
            } catch (PDOException $error) {
                if (! str_contains($error->getMessage(), '[2002]') || microtime(true) + $wait / 1e6 > $deadline) {
                    throw new RuntimeException('Cannot connect to the target\'s database: '.$error->getMessage());
                }

                usleep(random_int(intdiv($wait, 2), $wait));
                $wait = min($wait * 2, 1_000_000);
            }
        }
    }
}
