<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Backup\BackupError;
use Release\Backup\BackupSet;
use Release\Backup\RecoveryKey;
use Release\Core\ArchiveError;
use Release\Core\Manifest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'backup:seal', description: 'Encrypt a database dump and/or a media folder into a new backup set')]
final class BackupSealCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('set', InputArgument::REQUIRED, 'The set folder to create; must not exist')
            ->addOption('public-key', null, InputOption::VALUE_REQUIRED, 'The recovery public key (base64, from backup:keygen)')
            ->addOption('database', null, InputOption::VALUE_REQUIRED, 'A database dump file, encrypted as it is')
            ->addOption('media', null, InputOption::VALUE_REQUIRED, 'A media folder, archived and encrypted as one stream')
            ->addOption('release-manifest', null, InputOption::VALUE_REQUIRED, 'The active release\'s manifest, to record its name, commit and migrations')
            ->setHelp(<<<'HELP'
                Streams everything in 64 KiB chunks, so memory stays small whatever
                the size of the media. Making the dump, and pausing writes while it is
                made, is the caller's part.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $context = [];
            $manifest = $input->getOption('release-manifest');

            if (is_string($manifest)) {
                $context = BackupSet::contextFromManifest(Manifest::fromJson((string) @file_get_contents($manifest)));
            }

            $set = (string) $input->getArgument('set');
            $database = $input->getOption('database');
            $media = $input->getOption('media');
            BackupSet::seal(
                $set,
                RecoveryKey::fromPublic((string) $input->getOption('public-key')),
                is_string($database) ? $database : null,
                is_string($media) ? $media : null,
                $context,
            );
        } catch (BackupError|ArchiveError $error) {
            $output->writeln('<error>Backup failed.</error>');
            $output->writeln($error->getMessage());

            return Command::FAILURE;
        }

        $output->writeln('<info>Sealed</info> '.$set);

        return Command::SUCCESS;
    }
}
