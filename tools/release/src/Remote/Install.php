<?php

declare(strict_types=1);

namespace Release\Remote;

use Closure;
use Release\Backup\RecoveryKey;
use Release\Host\Activator;
use Release\Host\Templates;
use Release\Operation\Journal;
use Release\Operation\Lock;
use RuntimeException;

/**
 * The first installation of a target, on a target found empty: its
 * private folder absent or holding only incoming/, the website's folder
 * present (the host makes it) without an index.php or storage, and the
 * database without a table. Then:
 *
 * - the private layout with its modes (the route to the public media
 *   0711, everything else 0700 and 0600), the settings sent by the
 *   operator moved to shared/.env (0600), and the recovery public key;
 * - prepare: the release checked (SHA-256, inspection), unpacked, its
 *   caches built;
 * - migrate: every migration, then site:mark-target;
 * - activate: the front controller as the website's index.php, the cron
 *   wrapper, the storage link (made with ln, as PHP's symlink() is
 *   disabled on the host), the public files, and the pointer;
 * - check, and the operation closed.
 *
 * The website folder's own .htaccess lines (a password, the Stripe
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

    /**
     * @param  array<string, mixed>  $params  archive, sha256, env (names in incoming/), recovery_public_key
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
        $env = $target->incoming((string) $params['env']);
        $key = RecoveryKey::fromPublic((string) $params['recovery_public_key']);
        self::assertEmpty($target, $env);

        foreach (self::FOLDERS as $folder => $mode) {
            $path = rtrim($layout->root.'/'.$folder, '/');

            if (! is_dir($path) && ! mkdir($path, $mode) && ! is_dir($path)) {
                throw new RuntimeException('Cannot make '.$path);
            }

            chmod($path, $mode);
        }

        if (! rename($env, $layout->env()) || ! chmod($layout->env(), 0600)) {
            throw new RuntimeException('Could not put the settings in place.');
        }

        self::write($layout->root.'/shared/recovery.pub', $key->publicBase64()."\n", 0600);

        $lock = Lock::acquire($layout->lock('deploy'), 'install');
        $journal = new Journal($layout->journal());
        $steps = new Steps($journal, 'install at '.gmdate('Ymd\THis\Z'), $say);
        $activator = new Activator($layout, $target->php);

        $release = $steps->run('prepare', function () use ($target, $params, $activator) {
            $release = Unpacker::unpack($target, $target->incoming((string) $params['archive']), (string) $params['sha256'])->releaseName();
            $activator->prepare($release);

            return $release;
        }, ['to' => null]);

        $steps->run('migrate', function () use ($target, $release) {
            $target->php->artisan($target->layout, $release, ['migrate', '--force']);
            $target->php->artisan($target->layout, $release, ['site:mark-target']);
        });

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

        $steps->run('check', fn () => Checks::assertPass($target, $release));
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

    private static function assertEmpty(Target $target, string $env): void
    {
        $layout = $target->layout;
        $problems = [];

        if (is_dir($layout->root)) {
            $extra = array_values(array_diff(scandir($layout->root) ?: [], ['.', '..', 'incoming']));

            if ($extra !== []) {
                $problems[] = 'The private folder is not empty: '.implode(', ', array_slice($extra, 0, 10));
            }
        }

        if (! is_dir($layout->public)) {
            $problems[] = 'The website folder does not exist (the host makes it): '.$layout->public;
        } else {
            foreach (['index.php', 'storage', 'build'] as $name) {
                if (file_exists($layout->public.'/'.$name) || is_link($layout->public.'/'.$name)) {
                    $problems[] = 'The website folder already holds '.$name.'.';
                }
            }
        }

        if (! is_file($env)) {
            $problems[] = 'The settings were not received.';
        } else {
            $settings = Env::read($env);

            if (($settings['SITE_TARGET'] ?? null) !== $target->name) {
                $problems[] = sprintf('The settings say SITE_TARGET=%s, not %s.', var_export($settings['SITE_TARGET'] ?? null, true), $target->name);
            }

            if (($settings['APP_KEY'] ?? '') === '') {
                $problems[] = 'The settings have no APP_KEY.';
            }

            try {
                $tables = (new Database($settings))->tables();

                if ($tables !== []) {
                    $problems[] = 'The database is not empty ('.count($tables).' tables).';
                }
            } catch (RuntimeException $error) {
                $problems[] = $error->getMessage();
            }
        }

        if ($problems !== []) {
            throw new Refused("The target is not empty or not ready; nothing was changed:\n- ".implode("\n- ", $problems));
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
