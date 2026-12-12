<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Artifact\Inspector;
use Release\Core\ArchiveError;
use Release\Core\Entry;
use Release\Core\Manifest;
use Release\Core\TarReader;
use Release\Plan\MigrationReviews;
use Release\Plan\Planner;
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
            ->addOption('sha256', null, InputOption::VALUE_REQUIRED, 'The SHA-256 the archive must have, from a record you trust')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Where to write the plan (default: releases/plans/)')
            ->setHelp(<<<'HELP'
                Compares the migrations of the two releases with the reviews the new
                release carries (database/migration-reviews.json) and gives the
                rollback class: none, compatible, incompatible or uncertain. Exits 0
                when the plan is deployable; an uncertain plan is not.

                It compares releases only. Checking the plan against the target's own
                migration ledger and current release happens on the host when the
                deploy begins (not built yet).
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $target = (string) $input->getOption('target');
        $from = $input->getOption('from');
        $archive = (string) $input->getArgument('archive');

        if (! in_array($target, self::TARGETS, true) || ! is_string($from)) {
            $output->writeln('<error>Give --target (staging or production) and --from (the release the target runs now).</error>');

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
            $current = $this->current($from);
            $reviews = $this->reviews($archive);
        } catch (ArchiveError $error) {
            $output->writeln('<error>'.$error->getMessage().'</error>');

            return Command::FAILURE;
        }

        $plan = (new Planner)->plan($target, $current, $inspection->manifest, $inspection->sha256, $reviews);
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
