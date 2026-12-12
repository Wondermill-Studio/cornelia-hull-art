<?php

declare(strict_types=1);

namespace Release\Artifact;

use Closure;
use Release\Core\ArchiveError;
use Release\Core\Extractor;
use Release\Core\PathRules;
use Release\Version;
use Symfony\Component\Process\Process;

/**
 * Builds a release of one exact commit.
 *
 * In a new temporary folder: the commit is taken from git as it was
 * committed (no working-tree changes, no ignored files), Composer installs
 * the production packages from the lock, npm installs from its lock and
 * Vite builds the assets. The packager then writes the archive, the
 * inspector checks it, and the smoke check unpacks it into another new
 * folder and builds Laravel's caches there with throwaway configuration.
 *
 * Every step runs with an environment made here, not the caller's: the
 * dev stack's database, mail and Stripe settings and anything Doppler
 * supplies never reach a build step, and nothing the build makes can
 * carry them. The database is SQLite in memory, so no step can touch a
 * real one.
 */
final class Builder
{
    /** Embedded in the built JavaScript as the site's name. */
    private const string APP_NAME = 'Cornelia Hull';

    /** @var Closure(string): void */
    private Closure $log;

    /** @param null|Closure(string): void $log */
    public function __construct(
        private readonly string $repository,
        private readonly string $outputDir,
        private readonly Packager $packager = new Packager,
        private readonly Inspector $inspector = new Inspector,
        ?Closure $log = null,
    ) {
        $this->log = $log ?? static function (string $line): void {};
    }

    public function build(string $ref, bool $smoke = true, bool $keep = false): Release
    {
        $commit = trim($this->run(['git', ...$this->git(), 'rev-parse', '--verify', '--end-of-options', $ref.'^{commit}'], $this->repository));
        $commitTime = (int) trim($this->run(['git', ...$this->git(), 'show', '-s', '--format=%ct', $commit], $this->repository));
        $work = $this->workFolder($commit);
        $source = $work.'/source';

        try {
            ($this->log)('Commit '.$commit);
            mkdir($source, 0700);
            $this->run(['git', ...$this->git(), 'archive', '--format=tar', '-o', $work.'/source.tar', $commit], $this->repository);
            $this->run(['tar', '-xf', $work.'/source.tar', '-C', $source], $work);
            unlink($work.'/source.tar');

            ($this->log)('Composer: production packages from the lock');
            $this->run(['composer', 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--no-progress', '--optimize-autoloader'], $source, 900);

            ($this->log)('npm: packages from the lock');
            $this->run(['npm', 'ci', '--no-audit', '--no-fund'], $source, 900);

            ($this->log)('Vite: the production build');
            $this->run(['npm', 'run', 'build'], $source, 900);

            ($this->log)('Packaging');
            $release = $this->packager->package(
                $source,
                $this->outputDir,
                $commit,
                $commitTime,
                $this->builder($source),
                $this->platform($source),
                ['package-lock.json' => (string) hash_file('sha256', $source.'/package-lock.json')],
            );

            ($this->log)('Inspecting '.basename($release->archive));
            $inspection = $this->inspector->inspect($release->archive, $release->sha256);

            if (! $inspection->passed()) {
                throw new ArchiveError("The new release failed inspection:\n- ".implode("\n- ", $inspection->problems));
            }

            if ($smoke) {
                ($this->log)('Smoke check: unpacking and building Laravel\'s caches with throwaway configuration');
                $this->smoke($release, $work);
            }

            return $release;
        } finally {
            if (! $keep) {
                Extractor::remove($work);
            } else {
                ($this->log)('Kept the build folder '.$work);
            }
        }
    }

    /**
     * Unpacks the release and runs what a target runs on it, against
     * throwaway storage and configuration: the configuration, route, event
     * and view caches, and the route list.
     */
    private function smoke(Release $release, string $work): void
    {
        $app = $work.'/smoke';
        (new Extractor)->extract($release->archive, $app);

        $storage = $work.'/storage';

        foreach (['app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'] as $folder) {
            mkdir($storage.'/'.$folder, 0700, true);
        }

        $env = ['LARAVEL_STORAGE_PATH' => $storage];

        foreach (['config:cache', 'route:cache', 'event:cache', 'view:cache'] as $command) {
            $this->run(['php', 'artisan', $command, '--no-interaction'], $app, 300, $env);
        }

        $routes = json_decode($this->run(['php', 'artisan', 'route:list', '--json', '--no-interaction'], $app, 300, $env), true);

        if (! is_array($routes) || count($routes) < 10) {
            throw new ArchiveError('The smoke check found too few routes in the unpacked release.');
        }
    }

    /** @return array<string, string> */
    private function builder(string $source): array
    {
        return [
            'tool' => Version::TOOL,
            'php' => PHP_VERSION,
            'composer' => $this->version(['composer', '--version', '--no-ansi'], $source),
            'node' => trim($this->run(['node', '--version'], $source)),
            'npm' => trim($this->run(['npm', '--version'], $source)),
        ];
    }

    /** @param list<string> $command */
    private function version(array $command, string $cwd): string
    {
        return preg_match('/\d+\.\d+\.\d+\S*/', $this->run($command, $cwd), $match) === 1 ? $match[0] : 'unknown';
    }

    /**
     * The PHP version and extensions the release needs, from composer.json
     * and the locked packages.
     *
     * @return array{php: string, extensions: list<string>}
     */
    private function platform(string $source): array
    {
        $composer = json_decode((string) file_get_contents($source.'/composer.json'), true);
        $lock = json_decode((string) file_get_contents($source.'/composer.lock'), true);

        if (! is_array($composer) || ! is_array($lock) || ! is_array($composer['require'] ?? null) || ! is_array($lock['packages'] ?? null)) {
            throw new ArchiveError('composer.json or composer.lock cannot be read.');
        }

        $requires = [$composer['require']];

        foreach ($lock['packages'] as $package) {
            if (is_array($package) && is_array($package['require'] ?? null)) {
                $requires[] = $package['require'];
            }
        }

        $extensions = array_fill_keys(PackagePolicy::EXTENSIONS, true);

        foreach ($requires as $require) {
            foreach (array_keys($require) as $name) {
                if (is_string($name) && str_starts_with($name, 'ext-')) {
                    $extensions[$name] = true;
                }
            }
        }

        ksort($extensions);

        return ['php' => (string) ($composer['require']['php'] ?? ''), 'extensions' => array_keys($extensions)];
    }

    /**
     * git refuses a repository owned by another user (the container maps the owner).
     *
     * @return list<string>
     */
    private function git(): array
    {
        return ['-c', 'safe.directory='.$this->repository];
    }

    private function workFolder(string $commit): string
    {
        $base = sys_get_temp_dir().'/cornelia-release-'.substr($commit, 0, 12).'-'.bin2hex(random_bytes(4));

        if (! @mkdir($base, 0700)) {
            throw new ArchiveError(sprintf('Cannot create the build folder %s.', PathRules::quote($base)));
        }

        return $base;
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $extra
     */
    private function run(array $command, string $cwd, int $timeout = 120, array $extra = []): string
    {
        $process = new Process($command, $cwd, [...$this->environment(), ...$extra], null, $timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            $output = trim($process->getErrorOutput()."\n".$process->getOutput());
            $tail = implode("\n", array_slice(explode("\n", $output), -25));

            throw new ArchiveError(sprintf("%s failed (exit %s):\n%s", implode(' ', array_slice($command, 0, 3)), $process->getExitCode() ?? '?', $tail));
        }

        return $process->getOutput();
    }

    /**
     * The environment every step gets: what the tools need to run and a
     * throwaway Laravel configuration. Everything else the caller's
     * environment holds is removed (false unsets it for the process).
     *
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        static $key = null;
        $key ??= 'base64:'.base64_encode(random_bytes(32));

        $removed = array_map(fn () => false, getenv());
        $kept = [];

        foreach (['PATH', 'HOME', 'COMPOSER_HOME', 'COMPOSER_CACHE_DIR', 'npm_config_cache', 'TMPDIR', 'LANG'] as $name) {
            $value = getenv($name);

            if (is_string($value)) {
                $kept[$name] = $value;
            }
        }

        return [
            ...$removed,
            ...$kept,
            'COMPOSER_NO_INTERACTION' => '1',
            'APP_NAME' => self::APP_NAME,
            'VITE_APP_NAME' => self::APP_NAME,
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => $key,
            'APP_URL' => 'https://release-build.invalid',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'LOG_CHANNEL' => 'stderr',
            'BROADCAST_CONNECTION' => 'null',
        ];
    }
}
