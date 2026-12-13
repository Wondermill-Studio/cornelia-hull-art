<?php

declare(strict_types=1);

namespace Release\Remote;

use Closure;
use Release\Host\Activator;
use Release\Host\Gate;
use Release\Host\Pointer;
use Release\Operation\Journal;
use Release\Operation\Lock;
use Release\Operation\Recovery;
use RuntimeException;
use Throwable;

/**
 * Changes an installed target's settings (shared/.env), for instance to
 * add Stripe's test keys, with writes paused:
 *
 * prepare  the new file must name the same target (SITE_TARGET) and carry
 *          the same APP_KEY (changing it would end every session and make
 *          what it encrypted unreadable: refused); its APP_URL must still
 *          name the website folder's host. The file in use is kept as
 *          shared/.env.previous (0600).
 * gate     writes paused and drained.
 * activate the new file put in place, copied into the active release, and
 *          its caches rebuilt.
 * check    the checks.
 * reopen   writes resume.
 *
 * If the change fails, the previous settings are put back, the caches
 * rebuilt and the checks run again, and the site reopens if they pass
 * (journalled as a second activate and check). No value is ever
 * printed: only the names of what was refused.
 *
 * It may also be run when the last operation was a settings change whose
 * checks did not pass (recovery says resume-checks): that is the way to
 * put right settings that were cut short.
 */
final class Settings
{
    /**
     * @param  array<string, mixed>  $params  env (the new settings' name in incoming/)
     * @param  Closure(string): void  $say
     * @return array<string, mixed>
     */
    public static function run(Target $target, array $params, Closure $say): array
    {
        if (! is_string($params['env'] ?? null)) {
            throw new Refused('A settings change needs the new settings.');
        }

        $layout = $target->layout;
        $incoming = $target->incoming($params['env']);
        $lock = Lock::acquire($layout->lock('deploy'), 'settings');
        $journal = new Journal($layout->journal());
        $release = (new Pointer($layout))->read();
        $resuming = self::afterFailedSettings($journal);

        if (! $resuming) {
            Steps::assertSettled($journal);

            if ($release === null || $layout->gateClosed()) {
                throw new Refused('The target has no open, active release whose settings could change.');
            }
        }

        if ($release === null) {
            throw new Refused('The target has no active release.');
        }

        Leftovers::remove($target, [$params['env']]);

        if (! is_file($incoming)) {
            throw new Refused('The new settings were not received.');
        }

        $target->assertIdentity();
        $problems = self::differences($target, Env::read($layout->env()), Env::read($incoming));

        if ($problems !== []) {
            @unlink($incoming);

            throw new Refused("The new settings are refused; nothing was changed:\n- ".implode("\n- ", $problems));
        }

        $steps = new Steps($journal, 'settings at '.gmdate('Ymd\THis\Z'), $say);
        $gate = new Gate($layout, $target->php);
        $activator = new Activator($layout, $target->php);
        $previous = $layout->env().'.previous';

        // After a settings change cut short, the file in use may be the
        // unchecked one: the previous settings already kept stay.
        $steps->run('prepare', fn () => $resuming && is_file($previous) ? null : self::copy($layout->env(), $previous), ['to' => $release]);
        $steps->run('gate', function () use ($gate, $release, $layout) {
            if (! $layout->gateClosed()) {
                $gate->close($release);
            }

            $gate->drain(Deploy::DRAIN_SECONDS);
        });

        try {
            $steps->run('activate', function () use ($incoming, $layout, $activator, $release) {
                if (! chmod($incoming, 0600) || ! rename($incoming, $layout->env())) {
                    throw new RuntimeException('Could not put the new settings in place.');
                }

                $activator->prepare($release);
            });
            $steps->run('check', fn () => Checks::assertPass($target, $release));
        } catch (Throwable $error) {
            @unlink($incoming);
            ($say)('The new settings failed; putting the previous ones back.');
            $steps->run('activate', function () use ($previous, $layout, $activator, $release) {
                self::copy($previous, $layout->env());
                $activator->prepare($release);
            }, ['restore' => 'shared/.env.previous']);
            $steps->run('check', fn () => Checks::assertPass($target, $release));
            $steps->run('reopen', fn () => $gate->open($release), ['release' => $release]);
            $lock->release();

            throw new RuntimeException('The new settings did not pass and were not kept; the previous settings are back and the site is open again. What failed: '.$error->getMessage());
        }

        $steps->run('reopen', fn () => $gate->open($release), ['release' => $release]);
        $lock->release();

        return [
            'summary' => sprintf('%s runs %s with the new settings; the previous ones are kept as shared/.env.previous.', $target->name, $release),
            'release' => $release,
            'changed' => self::changedNames(Env::read($previous), Env::read($layout->env())),
            'operation' => $steps->operation,
        ];
    }

    /**
     * @param  array<string, string>  $current
     * @param  array<string, string>  $next
     * @return list<string>
     */
    public static function differences(Target $target, array $current, array $next): array
    {
        $problems = [];

        if (($next['SITE_TARGET'] ?? null) !== $target->name) {
            $problems[] = sprintf('The new settings say SITE_TARGET=%s, not %s.', var_export($next['SITE_TARGET'] ?? null, true), $target->name);
        }

        $key = $next['APP_KEY'] ?? '';

        if ($key === '' || ! hash_equals($current['APP_KEY'] ?? '', $key)) {
            $problems[] = 'The new settings have another APP_KEY (or none). Changing it would sign everyone out and make what it encrypted unreadable: refused.';
        }

        if (($url = $target->urlProblem($next)) !== null) {
            $problems[] = $url;
        }

        return $problems;
    }

    /**
     * The names whose values differ, never the values.
     *
     * @param  array<string, string>  $before
     * @param  array<string, string>  $after
     * @return list<string>
     */
    private static function changedNames(array $before, array $after): array
    {
        $names = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $name) {
            if (($before[$name] ?? null) !== ($after[$name] ?? null)) {
                $names[] = (string) $name;
            }
        }

        sort($names);

        return $names;
    }

    private static function afterFailedSettings(Journal $journal): bool
    {
        try {
            $assessment = (new Recovery)->assess($journal->read());
        } catch (Throwable) {
            return false;
        }

        return $assessment['verdict'] === Recovery::RESUME_CHECKS && str_starts_with((string) $assessment['operation'], 'settings at ');
    }

    private static function copy(string $from, string $to): void
    {
        $partial = $to.'.partial-'.bin2hex(random_bytes(4));

        if (! copy($from, $partial) || ! chmod($partial, 0600) || ! rename($partial, $to)) {
            @unlink($partial);

            throw new RuntimeException('Could not copy the settings ('.basename($from).' to '.basename($to).').');
        }
    }
}
