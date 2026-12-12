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

    public function serverVersion(): string
    {
        $query = $this->driver() === 'sqlite' ? 'SELECT sqlite_version()' : 'SELECT VERSION()';

        return self::column($this->connect(), $query)[0] ?? '';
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

    /** Where the dump client is looked for (as the host's shell would, without its user's own folders). */
    public const string DUMP_PATH = '/usr/local/bin:/usr/bin:/bin';

    /**
     * The dump client a backup uses (mariadb-dump, else mysqldump), found
     * by its full path and asked its version. Without it a deploy that
     * migrates cannot back up first, and is stopped before migrating.
     *
     * @return array{name: string|null, path: string|null, version: string|null, problem: string|null}
     */
    public static function dumpClient(): array
    {
        foreach (['mariadb-dump', 'mysqldump'] as $name) {
            foreach (explode(':', self::DUMP_PATH) as $folder) {
                $path = $folder.'/'.$name;

                if (! is_file($path) || ! is_executable($path)) {
                    continue;
                }

                $process = proc_open([$path, '--version'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => self::DUMP_PATH]);

                if (! is_resource($process)) {
                    return ['name' => $name, 'path' => $path, 'version' => null, 'problem' => 'It is there but could not be started.'];
                }

                $output = trim((string) stream_get_contents($pipes[1]).' '.(string) stream_get_contents($pipes[2]));
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = proc_close($process);

                return $exit === 0
                    ? ['name' => $name, 'path' => $path, 'version' => mb_substr($output, 0, 200), 'problem' => null]
                    : ['name' => $name, 'path' => $path, 'version' => null, 'problem' => 'It is there but "--version" failed (exit '.$exit.'): '.mb_substr($output, 0, 200)];
            }
        }

        return ['name' => null, 'path' => null, 'version' => null, 'problem' => 'Neither mariadb-dump nor mysqldump is in '.self::DUMP_PATH.': a deploy that migrates cannot back up first, and would stop before migrating.'];
    }

    /**
     * Writes a gzip-compressed dump to $to (a new file, mode 0600). On
     * MariaDB, the dump client in one transaction, its password passed in a
     * file of mode 0600 beside the dump and never on its command line.
     * Every write is checked, and the file is read back through before it
     * is used: a MariaDB dump must end with the client's "Dump completed"
     * line, an SQLite copy must be as long as the database file.
     */
    public function dump(string $to): void
    {
        if (file_exists($to)) {
            throw new RuntimeException('The dump\'s file already exists.');
        }

        touch($to);
        chmod($to, 0600);

        if ($this->driver() === 'sqlite') {
            $from = (string) ($this->env['DB_DATABASE'] ?? '');
            $this->compress($from, $to);
            $read = self::readThrough($to);

            if ($read['size'] !== filesize($from)) {
                throw new RuntimeException('The database copy reads back short.');
            }

            return;
        }

        $client = self::dumpClient();

        if ($client['path'] === null || $client['problem'] !== null) {
            throw new RuntimeException('No dump client: '.$client['problem']);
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
                $client['path'], '--defaults-extra-file='.$options, '--single-transaction', '--quick', '--routines', '--triggers',
                '--hex-blob', '--no-tablespaces', '--skip-dump-date', '--default-character-set=utf8mb4', (string) ($this->env['DB_DATABASE'] ?? ''),
            ], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $log, 'w']], $pipes, null, ['PATH' => self::DUMP_PATH]);

            if (! is_resource($process)) {
                throw new RuntimeException('Could not start '.$client['name'].'.');
            }

            $out = gzopen($to, 'wb6');

            if ($out === false) {
                throw new RuntimeException('Cannot write the dump.');
            }

            while (! feof($pipes[1])) {
                $chunk = fread($pipes[1], 1 << 16);

                if ($chunk === false) {
                    throw new RuntimeException('Could not read the dump client\'s output.');
                }

                if ($chunk !== '' && gzwrite($out, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Could not write the dump (the disk may be full).');
                }
            }

            if (! gzclose($out)) {
                throw new RuntimeException('Could not finish writing the dump (the disk may be full).');
            }

            fclose($pipes[1]);
            $status = proc_close($process);
            $errors = (string) @file_get_contents($log);

            if ($status !== 0) {
                throw new RuntimeException($client['name'].' failed (exit '.$status.'): '.substr(trim($errors), 0, 400));
            }

            if (! str_contains(self::readThrough($to)['tail'], '-- Dump completed')) {
                throw new RuntimeException('The dump does not end with the client\'s "Dump completed" line: it is not whole.');
            }
        } finally {
            @unlink($options);
            @unlink($log);
        }
    }

    /**
     * Reads a gzip file to its end, as a restore would.
     *
     * @return array{size: int, tail: string}
     */
    private static function readThrough(string $file): array
    {
        $in = gzopen($file, 'rb');

        if ($in === false) {
            throw new RuntimeException('Cannot read the dump back.');
        }

        $size = 0;
        $tail = '';

        try {
            while (! gzeof($in)) {
                $chunk = gzread($in, 1 << 16);

                if ($chunk === false) {
                    throw new RuntimeException('The dump does not read back: it is damaged.');
                }

                $size += strlen($chunk);
                $tail = substr($tail.$chunk, -512);
            }
        } finally {
            gzclose($in);
        }

        return ['size' => $size, 'tail' => $tail];
    }

    private function compress(string $from, string $to): void
    {
        $in = @fopen($from, 'rb');
        $out = gzopen($to, 'wb6');

        if ($in === false || $out === false) {
            throw new RuntimeException('Cannot copy the database file.');
        }

        try {
            while (! feof($in)) {
                $chunk = fread($in, 1 << 16);

                if ($chunk === false || ($chunk !== '' && gzwrite($out, $chunk) !== strlen($chunk))) {
                    throw new RuntimeException('Could not copy the database file (the disk may be full).');
                }
            }
        } finally {
            fclose($in);
        }

        if (! gzclose($out)) {
            throw new RuntimeException('Could not finish the database copy (the disk may be full).');
        }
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
