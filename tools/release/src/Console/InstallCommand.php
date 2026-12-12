<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Artifact\Inspector;
use Release\Backup\RecoveryKey;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'install', description: 'Install a release on an empty target: layout, settings, migrations, front controller, cron wrapper')]
final class InstallCommand extends RemoteCommand
{
    protected function configure(): void
    {
        $this->addTarget()
            ->addArgument('archive', InputArgument::REQUIRED, 'The release to install (.tar.gz)')
            ->addOption('sha256', null, InputOption::VALUE_REQUIRED, 'The SHA-256 the archive must have, from a record you trust')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'The target\'s settings (for example from doppler secrets download); sent, never printed')
            ->addOption('recovery-public-key', null, InputOption::VALUE_REQUIRED, 'The backup recovery public key (base64, from backup:keygen)')
            ->setHelp(<<<'HELP'
                The target must be empty: its private folder absent (or holding only
                incoming/), the website folder present without index.php, storage or
                build, and the database without tables. The settings must name this
                target (SITE_TARGET). Afterwards, add the one cron entry it prints in
                hPanel.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $archive = (string) $input->getArgument('archive');
        $env = $input->getOption('env-file');
        $key = $input->getOption('recovery-public-key');

        if (! is_string($env) || ! is_file($env) || ! is_string($key)) {
            $output->writeln('<error>Give --env-file (a readable file) and --recovery-public-key.</error>');

            return Command::INVALID;
        }

        RecoveryKey::fromPublic($key);
        $sha256 = $input->getOption('sha256');
        $inspection = (new Inspector)->inspect($archive, is_string($sha256) ? $sha256 : null);

        if (! $inspection->passed() || $inspection->sha256 === null) {
            $output->writeln('<error>The release does not pass inspection:</error>');

            foreach ($inspection->problems as $problem) {
                $output->writeln('- '.$problem);
            }

            return Command::FAILURE;
        }

        $client = $this->client($input, $output);

        try {
            $name = $client->send($archive, basename($archive));
            $settings = $client->send($env, 'settings-'.bin2hex(random_bytes(6)).'.env');
            $answer = $client->call('install', ['archive' => $name, 'sha256' => $inspection->sha256, 'env' => $settings, 'recovery_public_key' => $key]);

            if (($answer['ok'] ?? false) !== true) {
                $client->call('discard', ['name' => $settings]);
            }

            $client->call('discard', ['name' => $name]);
        } finally {
            $client->finish();
        }

        $exit = $this->show($answer, $input, $output);

        if ($exit === Command::SUCCESS && is_string($answer['cron'] ?? null)) {
            $output->writeln('The one cron entry, every minute, in hPanel:  '.$answer['cron']);
        }

        return $exit;
    }
}
