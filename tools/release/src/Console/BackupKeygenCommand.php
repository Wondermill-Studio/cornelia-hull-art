<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Backup\BackupError;
use Release\Backup\RecoveryKey;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'backup:keygen', description: 'Make the owner\'s backup recovery key pair (writes one new local file)')]
final class BackupKeygenCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('key-file', InputArgument::REQUIRED, 'Where to write the private key; must not exist')
            ->setHelp(<<<'HELP'
                Writes the key pair to a new file of mode 0600 and prints the public
                key. Give the public key to each target; keep the file off every host
                and out of the application's secrets, with a copy wherever you keep
                recovery material. Without it no backup can be restored.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $key = RecoveryKey::generate();

        try {
            $key->save((string) $input->getArgument('key-file'));
        } catch (BackupError $error) {
            $output->writeln('<error>'.$error->getMessage().'</error>');

            return Command::FAILURE;
        }

        $output->writeln('public key   '.$key->publicBase64());
        $output->writeln('fingerprint  '.$key->fingerprint());

        return Command::SUCCESS;
    }
}
