<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Artifact\Inspector;
use Release\Core\ArchiveError;
use Release\Core\Entry;
use Release\Core\Manifest;
use Release\Core\TarReader;
use Release\Deploy\Client;
use Release\Deploy\TargetConfig;
use Release\Plan\DeployPlan;
use Release\Plan\MigrationReviews;
use Release\Plan\Planner;
use Release\Remote\Target;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'plan', description: 'Plan deploying a release over the current one: migrations and rollback class (writes a local plan file only)')]
final class PlanCommand extends Command
{
    private const array TARGETS = ['staging', 'production'];

    public function __construct(private readonly string $repository)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('archive', InputArgument::REQUIRED, 'The release to deploy (.tar.gz)')
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'staging or production')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'The release the target runs now: its archive or its .manifest.json')
            ->addOption('from-target', null, InputOption::VALUE_REQUIRED, 'Read the release the target runs, and its migrations, from the target itself (a name under targets/ or a settings file)')
            ->addOption('sha256', null, InputOption::VALUE_REQUIRED, 'The SHA-256 the archive must have, from a record you trust')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Where to write the plan (default: releases/plans/)')
            ->setHelp(<<<'HELP'
                Compares the migrations of the two releases with the reviews the new
                release carries (database/migration-reviews.json) and gives the
                rollback class: none, compatible, incompatible or uncertain. Exits 0
                when the plan is deployable; an uncertain plan is not.

                With --from-target the current release is read from the target, and
                its migration ledger must match that release's migrations exactly.
                Either way, the deploy checks the target against the plan again on
                the host before it changes anything.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $target = (string) $input->getOption('target');
        $from = $input->getOption('from');
        $fromTarget = $input->getOption('from-target');
        $archive = (string) $input->getArgument('archive');

        if (is_string($fromTarget)) {
            try {
                [$current, $target, $ahead] = $this->fromTarget($fromTarget, $target, $output);
            } catch (RuntimeException $error) {
                $output->writeln('<error>'.$error->getMessage().'</error>');

                return Command::FAILURE;
            }
        }

        if (! in_array($target, self::TARGETS, true) || (! is_string($from) && ! isset($current))) {
            $output->writeln('<error>Give --target (staging or production) and --from (the release the target runs now), or --from-target.</error>');

            return Command::INVALID;
        }

        $sha256 = $input->getOption('sha256');
        $inspection = (new Inspector)->inspect($archive, is_string($sha256) ? $sha256 : null);

        if (! $inspection->passed() || $inspection->manifest === null || $inspection->sha256 === null) {
            $output->writeln('<error>The release does not pass inspection:</error>');

            foreach ($inspection->problems as $problem) {
                $output->writeln('- '.$problem);
            }

            return Command::FAILURE;
        }

        try {
            $current ??= $this->current((string) $from);
            $reviews = $this->reviews($archive);
        } catch (ArchiveError $error) {
            $output->writeln('<error>'.$error->getMessage().'</error>');

            return Command::FAILURE;
        }

        $plan = (new Planner)->plan($target, $current, $inspection->manifest, $inspection->sha256, $reviews);

        // After a code-only rollback the database is ahead of the release it
        // runs, by migrations of a later release. Deploying that release (or
        // one after it) again is the way forward: they are expected as run.
        if (($ahead ?? []) !== []) {
            $carried = Target::migrationNames($inspection->manifest->migrations);
            $foreign = array_diff($ahead, $carried);

            if ($foreign !== []) {
                $output->writeln('<error>The target\'s database has run migrations neither release carries: '.implode(', ', $foreign).'. Plan nothing until that is understood.</error>');

                return Command::FAILURE;
            }

            $plan = new DeployPlan($plan->target, $plan->fromRelease, $plan->fromCommit, $plan->toRelease, $plan->toCommit, $plan->toSha256, $plan->rollbackClass,
                $plan->addedMigrations, [...$plan->reasons, 'The database has already run '.implode(', ', $ahead).' (it is ahead of the release it runs, after a rollback).'],
                [...$plan->expectedApplied, ...array_map(fn (string $name) => 'database/migrations/'.$name.'.php', $ahead)]);
        }
        $out = $input->getOption('out');
        $file = is_string($out) ? $out : $this->repository.'/releases/plans/'.$plan->toRelease.'.'.$target.'.plan.json';

        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }

        file_put_contents($file, $plan->toJson());

        $output->writeln(sprintf('%s: %s → %s', $target, $plan->fromRelease, $plan->toRelease));
        $output->writeln('rollback class  '.$plan->rollbackClass);
        $output->writeln(sprintf('migrations      %d added%s', count($plan->addedMigrations), $plan->needsBackup() ? '; a verified backup comes first' : ''));

        foreach ($plan->reasons as $reason) {
            $output->writeln('- '.$reason);
        }

        $output->writeln('plan            '.$file);

        if (! $plan->deployable()) {
            $output->writeln('<error>Not deployable: the outcome would be uncertain.</error>');

            return Command::FAILURE;
        }

        if ($plan->needsAcknowledgement()) {
            $output->writeln('<comment>Deployable only with the owner\'s acknowledgement: going back would need a forward fix or a restore.</comment>');
        }

        return Command::SUCCESS;
    }

    /** @return array{Manifest, string, list<string>} the target's current release, its name, and migrations run that the release does not carry */
    private function fromTarget(string $settings, string $target, OutputInterface $output): array
    {
        $config = TargetConfig::resolve($settings, $this->repository.'/tools/release');

        if ($target !== '' && $target !== $config->name) {
            throw new RuntimeException(sprintf('--target is %s but %s is %s.', $target, $config->source, $config->name));
        }

        $client = new Client($config, $config->connect(), $this->repository.'/tools/release', fn (string $line) => $output->writeln('<comment>'.$line.'</comment>'));

        try {
            $status = $client->call('status');

            if (($status['ok'] ?? false) !== true || ($status['installed'] ?? false) !== true || ! is_string($status['current'] ?? null)) {
                throw new RuntimeException('The target is not installed or has no active release: '.json_encode($status['error'] ?? $status['current'] ?? null));
            }

            $answer = $client->call('manifest', ['release' => $status['current']]);
        } finally {
            $client->finish();
        }

        if (! is_array($answer['manifest'] ?? null)) {
            throw new RuntimeException('The target did not give its release\'s manifest.');
        }

        $manifest = Manifest::fromJson((string) json_encode($answer['manifest'], JSON_UNESCAPED_SLASHES));
        $applied = is_array($status['database'] ?? null) && is_array($status['database']['applied'] ?? null) ? $status['database']['applied'] : null;
        $expected = Target::migrationNames($manifest->migrations);

        if ($applied === null) {
            throw new RuntimeException('The target\'s migration ledger could not be read.');
        }

        sort($applied);
        sort($expected);

        $missing = array_values(array_diff($expected, $applied));

        if ($missing !== []) {
            throw new RuntimeException('The target\'s database has not run all of its release\'s migrations; plan nothing until that is understood. Not run: '.implode(', ', $missing));
        }

        $output->writeln($config->name.' runs '.$manifest->releaseName().', with its '.count($applied).' migrations run.');

        return [$manifest, $config->name, array_values(array_diff($applied, $expected))];
    }

    private function current(string $from): Manifest
    {
        if (str_ends_with($from, '.json')) {
            $json = @file_get_contents($from);

            if ($json === false) {
                throw new ArchiveError('Cannot read '.$from.'.');
            }

            return Manifest::fromJson($json);
        }

        $inspection = (new Inspector)->inspect($from);

        if ($inspection->manifest === null || ! $inspection->passed()) {
            throw new ArchiveError('The current release ('.$from.') does not pass inspection.');
        }

        return $inspection->manifest;
    }

    private function reviews(string $archive): MigrationReviews
    {
        $stream = null;
        $sink = function (Entry $entry) use (&$stream) {
            return $entry->path === MigrationReviews::FILE ? ($stream = fopen('php://temp', 'w+b') ?: null) : null;
        };

        foreach ((new TarReader($archive))->entries($sink) as $entry) {
            // Read through; the sink keeps the one file wanted.
        }

        if ($stream === null) {
            return new MigrationReviews;
        }

        rewind($stream);

        return MigrationReviews::fromJson((string) stream_get_contents($stream));
    }
}
