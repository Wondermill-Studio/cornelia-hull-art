<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Backup\BackupSet;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'backup', description: 'Make a backup set on a target (writes paused for the while), and optionally fetch and check it here')]
final class BackupCommand extends RemoteCommand
{
    protected function configure(): void
    {
        $this->addTarget()
            ->addOption('pull', null, InputOption::VALUE_REQUIRED, 'A folder here to copy the set into (it is checked after copying, without the key)')
            ->addOption('set', null, InputOption::VALUE_REQUIRED, 'Fetch this existing set instead of making one (with --pull)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $client = $this->client($input, $output);
        $pull = $input->getOption('pull');
        $existing = $input->getOption('set');

        try {
            if (is_string($existing)) {
                if (preg_match('/^\d{8}T\d{6}Z-[0-9a-f]{6}$/', $existing) !== 1 || ! is_string($pull)) {
                    $output->writeln('<error>--set takes a set id, with --pull.</error>');

                    return Command::INVALID;
                }

                $answer = ['ok' => true, 'summary' => 'Fetching set '.$existing.'.', 'set' => ['id' => $existing, 'path' => $client->config->root.'/shared/backups/'.$existing, 'files' => array_fill_keys(['set.json', 'contents.enc', 'database.enc', 'media.enc'], [])]];
            } else {
                $answer = $client->call('backup', [], 7200);
            }

            $exit = $this->show($answer, $input, $output);

            if ($exit !== Command::SUCCESS || ! is_string($pull) || ! is_array($answer['set'] ?? null)) {
                return $exit;
            }

            $set = $answer['set'];
            $local = rtrim($pull, '/').'/'.$set['id'];

            if (file_exists($local) || ! mkdir($local, 0700, true)) {
                $output->writeln('<error>Cannot make '.$local.' (it must not exist).</error>');

                return Command::FAILURE;
            }

            foreach (array_keys($set['files']) as $file) {
                $client->fetch($set['path'].'/'.$file, $local.'/'.$file);
            }
        } finally {
            $client->finish();
        }

        $problems = BackupSet::verify($local);

        if ($problems !== []) {
            $output->writeln('<error>The copy does not verify:</error>');

            foreach ($problems as $problem) {
                $output->writeln('- '.$problem);
            }

            return Command::FAILURE;
        }

        $output->writeln('<info>Copied to '.$local.' and checked without the key.</info> Decrypting it needs the private key: backup:verify '.$local.' --key=…');

        return Command::SUCCESS;
    }
}
