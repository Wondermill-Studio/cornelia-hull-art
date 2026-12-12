<?php

declare(strict_types=1);

namespace Release\Deploy;

use Release\Host\Layout;
use Release\Transport\Local;
use Release\Transport\Ssh;
use Release\Transport\Transport;
use RuntimeException;

/**
 * Where a target is and how to reach it, from a JSON file:
 * tools/release/targets/<name>.json (kept out of the repository: it holds
 * the account's user name and paths), or any file given by path. The
 * repository has an example for each kind and the rehearsal's own.
 *
 *   name       staging or production: what plans, settings and the
 *              database's mark must all say
 *   root       the target's private folder; public: the website's folder
 *   php        PHP 8.4 by its full path on the target
 *   transport  "ssh" (host, port, user, known_hosts, optional identity)
 *              or "local" (the target's folders are on this machine)
 */
final readonly class TargetConfig
{
    /** @param array{host: string, port: int, user: string, known_hosts: string, identity: string|null}|null $ssh */
    public function __construct(
        public string $name,
        public string $root,
        public string $public,
        public string $php,
        public string $transport,
        public ?array $ssh,
        public string $source,
    ) {}

    public static function resolve(string $nameOrFile, string $toolRoot): self
    {
        $byName = ! is_file($nameOrFile);

        if ($byName && preg_match('/^[a-z][a-z0-9-]*$/', $nameOrFile) !== 1) {
            throw new RuntimeException('A target is a name under targets/ (staging, production) or a file: '.$nameOrFile);
        }

        $file = $byName ? $toolRoot.'/targets/'.$nameOrFile.'.json' : $nameOrFile;

        if (! is_file($file)) {
            throw new RuntimeException('No target settings at '.$file.' (copy targets/staging.example.json and fill it in).');
        }

        $data = json_decode((string) file_get_contents($file), true);

        if (! is_array($data)) {
            throw new RuntimeException($file.' is not JSON.');
        }

        foreach (['name', 'root', 'public', 'php', 'transport'] as $key) {
            if (! is_string($data[$key] ?? null) || $data[$key] === '') {
                throw new RuntimeException($file.' has no '.$key.'.');
            }
        }

        if (! in_array($data['name'], ['staging', 'production'], true)) {
            throw new RuntimeException('A target is named staging or production.');
        }

        if ($byName && $data['name'] !== $nameOrFile) {
            throw new RuntimeException(sprintf('%s names the target "%s", not "%s": the file and the name asked for must agree.', $file, $data['name'], $nameOrFile));
        }

        // The same rules the helper applies, here before anything reaches the host.
        new Layout($data['root'], $data['public']);

        if (preg_match('#^/[A-Za-z0-9._/-]+$#', $data['php']) !== 1) {
            throw new RuntimeException('php is a full path on the target.');
        }

        $ssh = null;

        if ($data['transport'] === 'ssh') {
            $s = $data['ssh'] ?? null;

            if (! is_array($s) || ! is_string($s['host'] ?? null) || ! is_int($s['port'] ?? null) || ! is_string($s['user'] ?? null) || ! is_string($s['known_hosts'] ?? null)) {
                throw new RuntimeException($file.' needs ssh.host, ssh.port, ssh.user and ssh.known_hosts.');
            }

            $knownHosts = $s['known_hosts'][0] === '/' ? $s['known_hosts'] : dirname($toolRoot, 2).'/'.$s['known_hosts'];
            $ssh = ['host' => $s['host'], 'port' => $s['port'], 'user' => $s['user'], 'known_hosts' => $knownHosts, 'identity' => is_string($s['identity'] ?? null) ? $s['identity'] : null];
        } elseif ($data['transport'] !== 'local') {
            throw new RuntimeException('transport is "ssh" or "local".');
        }

        return new self($data['name'], $data['root'], $data['public'], $data['php'], $data['transport'], $ssh, $file);
    }

    public function connect(): Transport
    {
        if ($this->ssh === null) {
            return new Local;
        }

        return new Ssh($this->ssh['host'], $this->ssh['port'], $this->ssh['user'], $this->ssh['known_hosts'], $this->ssh['identity']);
    }

    /** @return array{name: string, root: string, public: string, php: string} what the helper is told of the target */
    public function forHelper(): array
    {
        return ['name' => $this->name, 'root' => $this->root, 'public' => $this->public, 'php' => $this->php];
    }
}
