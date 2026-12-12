<?php

declare(strict_types=1);

namespace Release\Remote;

use Closure;
use Release\Host\Activator;
use Release\Host\Gate;
use Release\Host\Pointer;
use Release\Operation\Journal;
use Release\Operation\Lock;
use RuntimeException;
use Throwable;

/**
 * Carries out a plan (`release plan`) on the target, refusing a target
 * that is not in the state the plan expected.
 *
 * prepare   the target is the plan's (its name, its settings' SITE_TARGET,
 *           its database's mark), runs the release the plan replaces, and
 *           has run exactly the migrations the plan expects; the archive
 *           is the one planned (SHA-256) and passes inspection here; it is
 *           unpacked and its caches built. Nothing the site uses changes.
 * gate      writes paused (the site's own 503) and the requests and cron
 *           runs in flight finished.
 * backup    when the plan migrates: a sealed, verified set. If it fails,
 *           the old release reopens and the deploy stops.
 * migrate   the new release's migrations. A failure leaves the gate
 *           closed for the owner (recovery says uncertain-database).
 * activate  public files published, then the pointer switched.
 * check     Checks; a failure leaves the gate closed.
 * reopen    writes resume, on the new release.
 */
final class Deploy
{
    public const float DRAIN_SECONDS = 150.0;

    /**
     * @param  array<string, mixed>  $params  plan (the plan file's fields), archive (its name in incoming/), acknowledged (bool)
     * @param  Closure(string): void  $say
     * @return array<string, mixed>
     */
    public static function run(Target $target, array $params, Closure $say): array
    {
        $plan = $params['plan'] ?? null;

        if (! is_array($plan) || ! is_string($params['archive'] ?? null)) {
            throw new Refused('A deploy needs the plan and the archive\'s name.');
        }

        $from = self::string($plan, 'from', 'release');
        $to = self::string($plan, 'to', 'release');
        $sha256 = self::string($plan, 'to', 'sha256');
        $layout = $target->layout;
        $lock = Lock::acquire($layout->lock('deploy'), 'deploy '.$to);
        $journal = new Journal($layout->journal());
        Steps::assertSettled($journal);

        if ($layout->gateClosed()) {
            throw new Refused('The gate is closed already: find out why (status, recover) before deploying.');
        }

        Leftovers::remove($target, [(string) $params['archive']]);
        $activator = new Activator($layout, $target->php);
        $problems = self::differences($target, $plan, (bool) ($params['acknowledged'] ?? false));

        try {
            $activator->assertRulesKept();
        } catch (RuntimeException $error) {
            $problems[] = $error->getMessage();
        }

        if ($problems !== []) {
            throw new Refused("The target is not as the plan expects; nothing was changed:\n- ".implode("\n- ", $problems));
        }

        $steps = new Steps($journal, 'deploy '.$to.' at '.gmdate('Ymd\THis\Z'), $say);
        $gate = new Gate($layout, $target->php);
        $migrates = is_array($plan['added_migrations'] ?? null) && $plan['added_migrations'] !== [];
        $backup = null;

        $steps->run('prepare', function () use ($target, $params, $sha256, $to, $plan, $activator) {
            $manifest = Unpacker::unpack($target, $target->incoming((string) $params['archive']), $sha256);

            if ($manifest->releaseName() !== $to) {
                throw new Refused('The archive holds '.$manifest->releaseName().', not '.$to.'.');
            }

            self::keepPlan($target, $to, $plan);
            $activator->prepare($to);
        }, ['from' => $from, 'to' => $to, 'sha256' => $sha256]);

        $steps->run('gate', function () use ($gate, $from) {
            $gate->close($from);
            $gate->drain(self::DRAIN_SECONDS);
        });

        if ($migrates || ($plan['needs_backup'] ?? false) === true) {
            try {
                $backup = $steps->run('backup', fn () => BackupMaker::make($target, $from));
            } catch (Throwable $error) {
                $steps->run('reopen', fn () => $gate->open($from), ['release' => $from, 'after' => 'backup failed']);

                throw $error;
            }
        }

        if ($migrates) {
            $steps->run('migrate', fn () => $target->php->artisan($layout, $to, ['migrate', '--force']));
        }

        $published = $steps->run('activate', function () use ($activator, $to) {
            $published = $activator->publish($to);
            $activator->switchTo($to);

            return $published;
        });

        $steps->run('check', fn () => Checks::assertPass($target, $to));
        $steps->run('reopen', fn () => $gate->open($to), ['release' => $to]);
        $lock->release();

        return [
            'summary' => sprintf('%s now runs %s (was %s).', $target->name, $to, $from),
            'from' => $from,
            'to' => $to,
            'operation' => $steps->operation,
            'published' => $published,
            'backup' => $backup === null ? null : ['id' => $backup['id'], 'files' => $backup['files']],
        ];
    }

    /**
     * Where the target differs from what the plan expected.
     *
     * @param  array<mixed>  $plan
     * @return list<string>
     */
    public static function differences(Target $target, array $plan, bool $acknowledged): array
    {
        $problems = [];

        if (($plan['version'] ?? null) !== 1) {
            return ['The plan is not a version 1 plan.'];
        }

        if (($plan['target'] ?? null) !== $target->name) {
            $problems[] = sprintf('The plan is for %s; this target is %s.', var_export($plan['target'] ?? null, true), $target->name);
        }

        if (($plan['deployable'] ?? false) !== true) {
            $problems[] = 'The plan is not deployable (its rollback class is uncertain).';
        }

        if (($plan['needs_acknowledgement'] ?? false) === true && ! $acknowledged) {
            $problems[] = 'The plan adds a migration the release before cannot work with: deploying it needs the owner\'s acknowledgement (--acknowledge-incompatible).';
        }

        $settings = $target->settingsTarget();

        if ($settings !== $target->name) {
            $problems[] = sprintf('The target\'s settings say SITE_TARGET=%s, not %s.', var_export($settings, true), $target->name);
        }

        $database = $target->database();
        $marked = $database->marker();

        if ($marked !== $target->name) {
            $problems[] = sprintf('The database is marked as %s\'s, not %s\'s.', var_export($marked, true), $target->name);
        }

        $expected = is_array($plan['expected'] ?? null) ? $plan['expected'] : [];
        $current = (new Pointer($target->layout))->read();

        $to = is_array($plan['to'] ?? null) ? ($plan['to']['release'] ?? null) : null;

        if ($current !== null && $to === $current) {
            $problems[] = $current.' is already the active release: deploying it again is refused (to rebuild its caches or change its settings, use settings).';
        }

        if ($current !== ($expected['active_release'] ?? null)) {
            $problems[] = sprintf('The target runs %s; the plan expected %s.', var_export($current, true), var_export($expected['active_release'] ?? null, true));
        }

        $wanted = array_map(fn ($path) => basename((string) $path, '.php'), is_array($expected['applied_migrations'] ?? null) ? $expected['applied_migrations'] : []);
        $applied = $database->applied();
        sort($wanted);
        sort($applied);

        if ($wanted !== $applied) {
            $missing = array_diff($wanted, $applied);
            $extra = array_diff($applied, $wanted);
            $problems[] = 'The database\'s migrations are not the ones the plan expected'
                .($missing === [] ? '' : '; not run: '.implode(', ', $missing))
                .($extra === [] ? '' : '; run but not expected: '.implode(', ', $extra)).'.';
        }

        return $problems;
    }

    /**
     * Each deploy's plan is kept on the target: a later rollback reads in
     * them which migrations were reviewed as compatible.
     *
     * @param  array<mixed>  $plan
     */
    private static function keepPlan(Target $target, string $to, array $plan): void
    {
        $folder = $target->layout->root.'/shared/deploys';

        if (! is_dir($folder) && ! mkdir($folder, 0700) && ! is_dir($folder)) {
            throw new RuntimeException('Cannot make shared/deploys.');
        }

        file_put_contents($folder.'/'.$to.'.plan.json', json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }

    /** @param array<mixed> $plan */
    private static function string(array $plan, string $section, string $field): string
    {
        $value = is_array($plan[$section] ?? null) ? ($plan[$section][$field] ?? null) : null;

        if (! is_string($value) || $value === '') {
            throw new Refused(sprintf('The plan has no %s.%s.', $section, $field));
        }

        return $value;
    }
}
