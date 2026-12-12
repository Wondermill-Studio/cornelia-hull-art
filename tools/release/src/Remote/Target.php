<?php

declare(strict_types=1);

namespace Release\Remote;

use Release\Core\Manifest;
use Release\Host\Layout;
use Release\Host\Php;
use RuntimeException;

/**
 * The target as the helper sees it on the host: its name (staging or
 * production), its folders, and PHP by its full path. Given by the local
 * side with every call; the helper keeps no settings of its own.
 */
final readonly class Target
{
    public const array NAMES = ['staging', 'production'];

    public function __construct(public string $name, public Layout $layout, public Php $php) {}

    /** @param array<string, mixed> $params */
    public static function from(array $params): self
    {
        $target = $params['target'] ?? null;

        if (! is_array($target) || ! is_string($target['name'] ?? null) || ! is_string($target['root'] ?? null)
            || ! is_string($target['public'] ?? null) || ! is_string($target['php'] ?? null)) {
            throw new Refused('The call names no target (name, root, public, php).');
        }

        if (! in_array($target['name'], self::NAMES, true)) {
            throw new Refused('A target is staging or production, not '.$target['name'].'.');
        }

        if (preg_match('#^/[A-Za-z0-9._/-]+$#', $target['php']) !== 1) {
            throw new Refused('PHP is named by its full path.');
        }

        try {
            $layout = new Layout($target['root'], $target['public']);
        } catch (RuntimeException $error) {
            throw new Refused($error->getMessage());
        }

        return new self($target['name'], $layout, new Php($target['php'], 900));
    }

    /**
     * Refuses unless the settings name this target and the database is
     * marked as its own: an operation must never act on one target with
     * another's settings or database.
     */
    public function assertIdentity(): void
    {
        $settings = $this->settingsTarget();

        if ($settings !== $this->name) {
            throw new Refused(sprintf('The target\'s settings say SITE_TARGET=%s, not %s.', var_export($settings, true), $this->name));
        }

        $marked = $this->database()->marker();

        if ($marked !== $this->name) {
            throw new Refused(sprintf('The database is marked as %s\'s, not %s\'s.', var_export($marked, true), $this->name));
        }
    }

    /**
     * Whether settings' APP_URL names the host whose website folder this
     * target serves (on Hostinger, …/domains/<host>/public_html).
     *
     * @param  array<string, string>  $settings
     */
    public function urlProblem(array $settings): ?string
    {
        $url = $settings['APP_URL'] ?? '';
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $folder = $this->layout->websiteHost();

        if ($host === '') {
            return 'The settings have no APP_URL with a host name.';
        }

        if ($folder === null) {
            return 'The website folder is not a host\'s folder (…/domains/<host>/public_html): '.$this->layout->public;
        }

        return $folder === $host ? null : sprintf('The website folder belongs to %s, but APP_URL names %s.', $folder, $host);
    }

    public function database(): Database
    {
        return new Database(Env::read($this->layout->env()));
    }

    /** The settings' SITE_TARGET, the one value of the file the helper reports. */
    public function settingsTarget(): ?string
    {
        return Env::read($this->layout->env())['SITE_TARGET'] ?? null;
    }

    public function manifest(string $release): Manifest
    {
        $json = @file_get_contents($this->layout->release($release).'/'.Manifest::FILE);

        if ($json === false) {
            throw new RuntimeException('Release '.$release.' has no manifest on the target.');
        }

        return Manifest::fromJson($json);
    }

    /** @return list<string> the releases unpacked on the target, oldest first */
    public function releases(): array
    {
        $names = array_values(array_filter(
            scandir($this->layout->root.'/releases') ?: [],
            fn (string $name) => preg_match(Layout::RELEASE_NAME, $name) === 1 && is_dir($this->layout->root.'/releases/'.$name),
        ));
        sort($names);

        return $names;
    }

    /** A file the local side sent, in incoming/, by its plain name. */
    public function incoming(string $name): string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}$/', $name) !== 1) {
            throw new Refused('Not a plain file name: '.$name);
        }

        return $this->layout->root.'/incoming/'.$name;
    }

    /**
     * @param  list<array{path: string, sha256: string}>  $migrations
     * @return list<string> their names as Laravel's ledger records them
     */
    public static function migrationNames(array $migrations): array
    {
        return array_map(fn (array $migration) => basename($migration['path'], '.php'), $migrations);
    }
}
