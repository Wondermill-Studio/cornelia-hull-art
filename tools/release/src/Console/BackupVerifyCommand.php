<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Backup\BackupError;
use Release\Backup\BackupSet;
use Release\Backup\RecoveryKey;
use Release\Core\ArchiveError;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'backup:verify', description: 'Check a backup set; with the key, decrypt and check every byte; optionally restore it into a new folder')]
final class BackupVerifyCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('set', InputArgument::REQUIRED, 'The set folder')
            ->addOption('key', null, InputOption::VALUE_REQUIRED, 'The private recovery key file')
            ->addOption('restore-to', null, InputOption::VALUE_REQUIRED, 'A folder that must not exist: unpack the dump and media there (needs --key)')
            ->setHelp(<<<'HELP'
                Without --key: the set's structure and each file's size and SHA-256,
                which shows a copy arrived intact. With --key: every chunk of every
                member is decrypted and checked, and nothing is written. A restore
                writes the dump (mode 0600) and media/ into the new folder; it loads
                nothing into a database.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $set = (string) $input->getArgument('set');
        $keyFile = $input->getOption('key');
        $restore = $input->getOption('restore-to');

        try {
            $key = is_string($keyFile) ? RecoveryKey::load($keyFile) : null;

            if (is_string($restore)) {
                if ($key === null) {
                    throw new BackupError('A restore needs --key.');
                }

                $restored = BackupSet::restore($set, $key, $restore);
                $output->writeln('<info>Restored</info> into '.$restore);
                $output->writeln('  dump   '.($restored['dump'] ?? '-'));
                $output->writeln('  media  '.($restored['media'] ?? '-'));

                return Command::SUCCESS;
            }

            $problems = BackupSet::verify($set, $key);
        } catch (BackupError|ArchiveError $error) {
            $output->writeln('<error>Refused.</error>');
            $output->writeln($error->getMessage());

            return Command::FAILURE;
        }

        if ($problems !== []) {
            $output->writeln('<error>Refused.</error>');

            foreach ($problems as $problem) {
                $output->writeln('- '.$problem);
            }

            return Command::FAILURE;
        }

        $output->writeln($key === null
            ? '<info>Passed</info> the check without the key: every file is as written. Decrypting needs --key.'
            : '<info>Passed:</info> every chunk decrypts and every member is what was backed up.');

        return Command::SUCCESS;
    }
}
