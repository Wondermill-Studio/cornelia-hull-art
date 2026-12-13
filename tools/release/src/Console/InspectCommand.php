<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Artifact\Inspector;
use Release\Core\Entry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'inspect', description: 'Check a release archive against its manifest and the package policy (changes nothing)')]
final class InspectCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('archive', InputArgument::REQUIRED, 'The .tar.gz to check')
            ->addOption('sha256', null, InputOption::VALUE_REQUIRED, 'The SHA-256 the archive must have, from a record you trust')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the result as JSON')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Also list every entry')
            ->setHelp(<<<'HELP'
                Reads every byte of the archive without unpacking it or running
                anything in it, so it is safe on an archive from anywhere. Exits 0
                only if the archive passes.

                Without --sha256 the archive is compared with NAME.sha256 beside it,
                if there is one; that file proves only that the two agree. Give
                --sha256 from a record you trust to know it is the release you
                meant.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $archive = (string) $input->getArgument('archive');
        $expected = $input->getOption('sha256');
        $source = 'given';

        if (! is_string($expected)) {
            $expected = self::sidecar($archive);
            $source = 'its .sha256 file';
        }

        $inspection = (new Inspector)->inspect($archive, $expected);
        $manifest = $inspection->manifest;

        if ($input->getOption('json')) {
            $output->writeln((string) json_encode([
                'archive' => $archive,
                'passed' => $inspection->passed(),
                'sha256' => $inspection->sha256,
                'sha256_checked_against' => $expected === null ? null : $source,
                'size' => $inspection->size,
                'release' => $manifest?->releaseName(),
                'commit' => $manifest?->commit,
                'files' => $manifest?->fileCount(),
                'bytes' => $manifest?->byteCount(),
                'migrations' => $manifest === null ? null : count($manifest->migrations),
                'platform' => $manifest?->platform,
                'builder' => $manifest?->builder,
                'problems' => $inspection->problems,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $inspection->passed() ? Command::SUCCESS : Command::FAILURE;
        }

        $output->writeln('archive    '.$archive);
        $output->writeln('sha256     '.($inspection->sha256 ?? '-').match (true) {
            $expected === null => '  (nothing to compare it with)',
            default => '  (compared with '.$source.')',
        });

        if ($manifest !== null) {
            $output->writeln('release    '.$manifest->releaseName());
            $output->writeln('commit     '.$manifest->commit);
            $output->writeln(sprintf('contents   %d files, %s unpacked; %s compressed', $manifest->fileCount(), BuildCommand::bytes($manifest->byteCount()), BuildCommand::bytes($inspection->size)));
            $output->writeln(sprintf('migrations %d', count($manifest->migrations)));
            $output->writeln(sprintf('platform   php %s; %s', $manifest->platform['php'], implode(', ', $manifest->platform['extensions'])));
            $output->writeln('built with '.implode(', ', array_map(fn ($tool, $version) => $tool.' '.$version, array_keys($manifest->builder), $manifest->builder)));

            if ($input->getOption('list')) {
                foreach ($manifest->entries as $entry) {
                    $output->writeln(sprintf('  %04o %10s  %s%s', $entry->mode, $entry->isDir() ? '' : $entry->size, $entry->path, $entry->type === Entry::DIR ? '/' : ''));
                }
            }
        }

        if ($inspection->passed()) {
            $output->writeln('<info>Passed.</info>');

            return Command::SUCCESS;
        }

        $output->writeln('<error>Refused.</error>');

        foreach ($inspection->problems as $problem) {
            $output->writeln('- '.$problem);
        }

        return Command::FAILURE;
    }

    private static function sidecar(string $archive): ?string
    {
        $file = $archive.'.sha256';

        if (! is_file($file)) {
            return null;
        }

        return preg_match('/^([0-9a-f]{64})\s/', (string) file_get_contents($file), $match) === 1 ? $match[1] : 'unreadable';
    }
}
