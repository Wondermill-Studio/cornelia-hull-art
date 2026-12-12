<?php

declare(strict_types=1);

namespace Release\Remote;

use Closure;
use Release\Backup\RecoveryKey;
use Release\Core\Extractor;
use Release\Host\Activator;
use Release\Host\Templates;
use Release\Operation\Journal;
use Release\Operation\Lock;
use RuntimeException;

/**
 * The first installation of a target, on a target found empty
 * (Release\Remote\Preflight: the private folder absent, holding only
 * incoming/, or what a first installation left when it stopped before
 * migrating; the website's folder present, made by the host, without an
 * index.php, storage or build (a missing password is only reported); the
 * settings naming this target and its website's host; the database
 * without a table). Nothing is made until those hold. Then:
 *
 * - the lock and the journal (the only folders made before the lock is
 *   held), and the same checks again under the lock;
 * - prepare: the private layout with its modes (the route to the public
 *   media 0711, everything else 0700 and 0600), the settings sent by the
 *   operator moved to shared/.env (0600), the recovery public key, the
 *   release checked (SHA-256, inspection), unpacked and its caches built,
 *   and site:check-target, refusing any fault an empty database does not
 *   explain. A failure here leaves nothing migrated or served, and the
 *   installation may be run again as it is;
 * - migrate: every migration, then site:mark-target;
 * - check: the checks, before anything is served;
 * - activate: the front controller as the website's index.php, the cron
 *   wrapper, the storage link (made with ln, as PHP's symlink() is
 *   disabled on the host), the public files, and the pointer. Only from
 *   here does the website run the application.
 *
 * The website folder's own .htaccess lines (the password, the Stripe
 * exception) are kept above the release marker.
 */
final class Install
{
    private const array FOLDERS = [
        '' => 0711,
        'releases' => 0700,
        'incoming' => 0700,
        'shared' => 0711,
        'shared/storage' => 0711,
        'shared/storage/app' => 0711,
        'shared/storage/app/public' => 0755,
        'shared/storage/app/private' => 0700,
        'shared/storage/framework' => 0700,
        'shared/storage/framework/cache' => 0700,
        'shared/storage/framework/cache/data' => 0700,
        'shared/storage/framework/sessions' => 0700,
        'shared/storage/framework/views' => 0700,
        'shared/storage/logs' => 0700,
        'shared/locks' => 0700,
        'shared/journal' => 0700,
        'shared/backups' => 0700,
        'shared/deploys' => 0700,
    ];

    /** Made before the lock is taken: the lock and the journal live there. */
    private const array FIRST = ['', 'shared', 'shared/locks', 'shared/journal'];

    /**
     * @param  array<string, mixed>  $params  archive, sha256, env (names in incoming/), recovery_public_key, extensions (the manifest's)
     * @param  Closure(string): void  $say
     * @return array<string, mixed>
     */
    public static function run(Target $target, array $params, Closure $say): array
    {
        foreach (['archive', 'sha256', 'env', 'recovery_public_key'] as $key) {
            if (! is_string($params[$key] ?? null) || $params[$key] === '') {
                throw new Refused('An installation needs '.$key.'.');
            }
        }

        $layout = $target->layout;
        $archive = (string) $params['archive'];
        $sha256 = (string) $params['sha256'];
        $envName = (string) $params['env'];
        $env = $target->incoming($envName);
        $key = RecoveryKey::fromPublic((string) $params['recovery_public_key']);
        $extensions = array_values(array_filter(is_array($params['extensions'] ?? null) ? $params['extensions'] : [], 'is_string'));
        self::assertReady($target, $env, $extensions, 'nothing was changed');

        foreach (self::FIRST as $folder) {
            self::folder($layout->root, $folder, self::FOLDERS[$folder]);
        }

        $lock = Lock::acquire($layout->lock('deploy'), 'install');
        self::assertReady($target, $env, $extensions, 'nothing more was changed');
        Leftovers::remove($target, [$archive, $envName]);

        $journal = new Journal($layout->journal());
        $steps = new Steps($journal, 'install at '.gmdate('Ymd\THis\Z'), $say);
        $activator = new Activator($layout, $target->php);

        $release = $steps->run('prepare', function () use ($target, $layout, $archive, $sha256, $env, $key, $activator) {
            foreach (self::FOLDERS as $folder => $mode) {
                self::folder($layout->root, $folder, $mode);
            }

            if (! chmod($env, 0600) || ! rename($env, $layout->env())) {
                throw new RuntimeException('Could not put the settings in place.');
            }

            self::write($layout->root.'/shared/recovery.pub', $key->publicBase64()."\n", 0600);
            $release = Unpacker::unpack($target, $target->incoming($archive), $sha256)->releaseName();

            // What an earlier attempt unpacked: nothing was ever migrated or served with it.
            foreach ($target->releases() as $other) {
                if ($other !== $release) {
                    Extractor::remove($layout->release($other));
                }
            }

            $activator->prepare($release);
            Checks::assertReadyToMigrate($target, $release);

            return $release;
        }, ['to' => null]);

        $steps->run('migrate', function () use ($target, $release) {
            $target->php->artisan($target->layout, $release, ['migrate', '--force']);
            $target->php->artisan($target->layout, $release, ['site:mark-target']);
        });

        // Before anything is served: a fault found now leaves the website as the host made it.
        $steps->run('check', fn () => Checks::assertPass($target, $release));

        $published = $steps->run('activate', function () use ($target, $release, $activator) {
            $layout = $target->layout;
            self::write($layout->public.'/index.php', Templates::frontController($layout), 0644);
            self::write($layout->root.'/cron.php', Templates::cron($layout, $target->php), 0600);
            self::link($layout->storage().'/app/public', $layout->public.'/storage');
            self::markRules($layout->public.'/.htaccess');
            $published = $activator->publish($release);
            $activator->switchTo($release);

            return $published;
        }, ['to' => $release]);

        $steps->mark('reopen', Journal::DONE, ['release' => $release]);
        $lock->release();

        return [
            'summary' => sprintf('%s is installed and runs %s.', $target->name, $release),
            'to' => $release,
            'operation' => $steps->operation,
            'published' => $published,
            'cron' => $target->php->binary.' '.$layout->root.'/cron.php',
        ];
    }

    /** @param list<string> $extensions */
    private static function assertReady(Target $target, string $env, array $extensions, string $outcome): void
    {
        $report = Preflight::inspect($target, is_file($env) ? Env::read($env) : null, $extensions);

        if ($report['refusals'] !== []) {
            throw new Refused('The target is not ready for an installation; '.$outcome.":\n- ".implode("\n- ", $report['refusals']));
        }
    }

    private static function folder(string $root, string $folder, int $mode): void
    {
        $path = rtrim($root.'/'.$folder, '/');

        if (! is_dir($path) && ! mkdir($path, $mode) && ! is_dir($path)) {
            throw new RuntimeException('Cannot make '.$path);
        }

        if (! chmod($path, $mode)) {
            throw new RuntimeException('Cannot set the mode of '.$path);
        }
    }

    /** The website folder's .htaccess, if the host or the owner made one, keeps its lines above the release marker. */
    private static function markRules(string $file): void
    {
        if (! is_file($file)) {
            return;
        }

        $current = (string) file_get_contents($file);

        if (! str_contains($current, Activator::RULES_MARKER)) {
            self::write($file, rtrim($current, "\n")."\n\n".Activator::RULES_MARKER."\n", 0644);
        }
    }

    private static function link(string $to, string $at): void
    {
        $process = proc_open(['ln', '-s', $to, $at], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => '/usr/bin:/bin']);

        if (! is_resource($process)) {
            throw new RuntimeException('Could not run ln.');
        }

        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0 || ! is_link($at)) {
            throw new RuntimeException('Could not make the storage link: '.trim($errors));
        }
    }

    private static function write(string $file, string $contents, int $mode): void
    {
        $partial = $file.'.partial-'.bin2hex(random_bytes(4));

        if (file_put_contents($partial, $contents) !== strlen($contents) || ! chmod($partial, $mode) || ! rename($partial, $file)) {
            @unlink($partial);

            throw new RuntimeException('Could not write '.$file);
        }
    }
}
