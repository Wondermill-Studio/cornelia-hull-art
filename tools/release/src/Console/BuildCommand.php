<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Artifact\Builder;
use Release\Core\ArchiveError;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'build', description: 'Build the release archive of one commit (changes local files only)')]
final class BuildCommand extends Command
{
    public function __construct(private readonly string $repository)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('commit', InputArgument::OPTIONAL, 'The commit to build (any name git accepts)', 'HEAD')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Where to write the archive', $this->repository.'/releases')
            ->addOption('no-smoke', null, InputOption::VALUE_NONE, 'Skip unpacking the archive and building Laravel\'s caches from it')
            ->addOption('keep', null, InputOption::VALUE_NONE, 'Keep the temporary build folder, to look into a failure')
            ->setHelp(<<<'HELP'
                Builds from the commit as committed: uncommitted changes and ignored
                files are never part of a release. Composer and npm install from
                their lock files; the build runs with throwaway configuration and
                none of the caller's environment.

                Writes NAME.tar.gz, NAME.sha256 and NAME.manifest.json, where NAME
                is cornelia-hull-art- followed by the commit's time (UTC) and its
                first twelve characters. Refuses to overwrite an existing archive.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $builder = new Builder(
            $this->repository,
            (string) $input->getOption('output'),
            log: fn (string $line) => $output->writeln('<comment>›</comment> '.$line),
        );

        try {
            $release = $builder->build(
                (string) $input->getArgument('commit'),
                smoke: ! $input->getOption('no-smoke'),
                keep: (bool) $input->getOption('keep'),
            );
        } catch (ArchiveError $error) {
            $output->writeln('<error>Build failed.</error>');
            $output->writeln($error->getMessage());

            return Command::FAILURE;
        }

        $manifest = $release->manifest;
        $output->writeln('');
        $output->writeln('<info>Built</info> '.$release->archive);
        $output->writeln('  release   '.$manifest->releaseName());
        $output->writeln('  commit    '.$manifest->commit);
        $output->writeln('  sha256    '.$release->sha256);
        $output->writeln(sprintf('  contents  %d files, %s unpacked; %s compressed', $manifest->fileCount(), self::bytes($manifest->byteCount()), self::bytes($release->size)));
        $output->writeln(sprintf('  migrations %d', count($manifest->migrations)));

        return Command::SUCCESS;
    }

    public static function bytes(int $bytes): string
    {
        return $bytes >= 1024 ** 2 ? sprintf('%.1f MiB', $bytes / 1024 ** 2) : sprintf('%.1f KiB', $bytes / 1024);
    }
}
