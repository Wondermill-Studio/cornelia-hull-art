<?php

declare(strict_types=1);

namespace Release\Transport;

use Closure;
use RuntimeException;

/**
 * A hosted target over OpenSSH, by key, with the host's key pinned: only
 * the known_hosts file named (kept in the repository; hashed host names),
 * strict checking, no prompts, and never a key learned on the way. With
 * no pinned key for the host it refuses before connecting.
 *
 * Remote commands are argument lists quoted for the host's POSIX shell.
 * Files go through ssh itself (cat into a partial file, then mv): no scp
 * or sftp subsystem is assumed.
 */
final class Ssh implements Transport
{
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $knownHosts,
        private readonly ?string $identity = null,
    ) {
        if (preg_match('/^[A-Za-z0-9.-]+$/', $host) !== 1 || preg_match('/^[a-z_][a-z0-9_-]*$/', $user) !== 1 || $port < 1 || $port > 65535) {
            throw new RuntimeException('Not a plain SSH host, user and port.');
        }

        if (! self::pins($knownHosts)) {
            throw new RuntimeException('No host key is pinned in '.$knownHosts.': add the target\'s key (verified with the owner) before connecting. Nothing was contacted.');
        }
    }

    /** Whether the file holds at least one host key line. */
    public static function pins(string $knownHosts): bool
    {
        $lines = is_file($knownHosts) ? file($knownHosts, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;

        foreach ($lines ?: [] as $line) {
            $line = trim($line);

            if ($line !== '' && $line[0] !== '#' && preg_match('/^\S+\s+(ssh-ed25519|ecdsa-sha2-\S+|ssh-rsa)\s+\S+/', $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $command
     * @return list<string> the local ssh command
     */
    public function command(array $command): array
    {
        $ssh = [
            'ssh',
            '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile='.$this->knownHosts,
            '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'UpdateHostKeys=no',
            '-o', 'ConnectTimeout=20',
            '-o', 'ServerAliveInterval=15',
            '-o', 'ServerAliveCountMax=4',
            '-o', 'LogLevel=ERROR',
            '-p', (string) $this->port,
        ];

        if ($this->identity !== null) {
            array_push($ssh, '-i', $this->identity, '-o', 'IdentitiesOnly=yes');
        }

        return [...$ssh, $this->user.'@'.$this->host, '--', implode(' ', array_map(self::quote(...), $command))];
    }

    public static function quote(string $argument): string
    {
        if ($argument !== '' && preg_match('#^[A-Za-z0-9_./=:@%+-]+$#', $argument) === 1) {
            return $argument;
        }

        return "'".str_replace("'", "'\\''", $argument)."'";
    }

    public function run(array $command, ?string $input = null, ?Closure $progress = null, float $timeout = 3600): Result
    {
        return (new Local)->run($this->command($command), $input, $progress, $timeout);
    }

    public function upload(string $local, string $remote): void
    {
        $result = $this->run(['sh', '-c', 'umask 077 && cat > "$1.partial" && mv -f "$1.partial" "$1"', 'upload', $remote], $local);

        if (! $result->succeeded()) {
            throw new RuntimeException('Could not send '.basename($local).': '.trim($result->errors));
        }
    }

    public function download(string $remote, string $local): void
    {
        if (file_exists($local)) {
            throw new RuntimeException($local.' exists already.');
        }

        if (! touch($local) || ! chmod($local, 0600)) {
            throw new RuntimeException('Cannot write '.$local);
        }

        // Straight into the file, never held in memory: a backup set's members can be large.
        $process = proc_open($this->command(['cat', $remote]), [0 => ['file', '/dev/null', 'r'], 1 => ['file', $local, 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            @unlink($local);

            throw new RuntimeException('Could not start ssh.');
        }

        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            @unlink($local);

            throw new RuntimeException('Could not fetch '.basename($remote).': '.trim($errors));
        }
    }

    public function describe(): string
    {
        return $this->user.'@'.$this->host.':'.$this->port;
    }
}
