<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Artifact\Inspector;
use Release\Backup\RecoveryKey;
use Release\Deploy\Client;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'install', description: 'Install a release on an empty target (or, with --check, only say what would stop it)')]
final class InstallCommand extends RemoteCommand
{
    protected function configure(): void
    {
        $this->addTarget()
            ->addArgument('archive', InputArgument::OPTIONAL, 'The release to install (.tar.gz); with --check, optional (its required PHP extensions are then checked too)')
            ->addOption('sha256', null, InputOption::VALUE_REQUIRED, 'The SHA-256 the archive must have, from a record you trust')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'The target\'s settings (for example from doppler secrets download); sent, never printed')
            ->addOption('recovery-public-key', null, InputOption::VALUE_REQUIRED, 'The backup recovery public key (base64, from backup:keygen)')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Change nothing: report what would stop an installation, and what the target has (PHP, database, dump client, disk, website folder)')
            ->setHelp(<<<'HELP'
                The target must be empty: its private folder absent (or holding only
                incoming/, or what a first installation left when it stopped before
                migrating), the website folder present without index.php, storage or
                build, and the database without tables. The settings must name this
                target (SITE_TARGET) and the website folder's host (APP_URL). On
                staging the website folder's .htaccess must already hold the host's
                password protection. Nothing is served until the migrated release
                has passed its checks. Afterwards, add the one cron entry it prints
                in hPanel.

                --check changes nothing on the target: the helper goes to a private
                folder of its own in the account's home and is removed, and the
                settings travel on its standard input. Exits 0 only when nothing
                would stop an installation.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $archive = $input->getArgument('archive');
        $env = $input->getOption('env-file');
        $key = $input->getOption('recovery-public-key');
        $check = $input->getOption('check') === true;

        if (! is_string($env) || ! is_file($env) || (! $check && (! is_string($key) || ! is_string($archive)))) {
            $output->writeln($check
                ? '<error>Give --env-file (a readable file).</error>'
                : '<error>Give the archive, --env-file (a readable file) and --recovery-public-key.</error>');

            return Command::INVALID;
        }

        $inspection = null;

        if (is_string($archive)) {
            $sha256 = $input->getOption('sha256');
            $inspection = (new Inspector)->inspect($archive, is_string($sha256) ? $sha256 : null);

            if (! $inspection->passed() || $inspection->sha256 === null || $inspection->manifest === null) {
                $output->writeln('<error>The release does not pass inspection:</error>');

                foreach ($inspection->problems as $problem) {
                    $output->writeln('- '.$problem);
                }

                return Command::FAILURE;
            }
        }

        $extensions = $inspection?->manifest === null ? [] : $inspection->manifest->platform['extensions'];
        $client = $this->client($input, $output);

        if ($check) {
            return $this->check($client, $env, $extensions, $input, $output);
        }

        RecoveryKey::fromPublic((string) $key);
        $sent = [];

        try {
            $sent[] = $name = basename((string) $archive);
            $client->send((string) $archive, $name);
            $sent[] = $settings = 'settings-'.bin2hex(random_bytes(6)).'.env';
            $client->send($env, $settings);
            $answer = $client->call('install', [
                'archive' => $name,
                'sha256' => $inspection->sha256,
                'env' => $settings,
                'recovery_public_key' => $key,
                'extensions' => $extensions,
            ]);
        } finally {
            $this->discard($client, $sent);
        }

        $exit = $this->show($answer, $input, $output);

        if ($exit === Command::SUCCESS && is_string($answer['cron'] ?? null)) {
            $output->writeln('The one cron entry, every minute, in hPanel:  '.$answer['cron']);
        }

        return $exit;
    }

    /** @param list<string> $extensions */
    private function check(Client $client, string $env, array $extensions, InputInterface $input, OutputInterface $output): int
    {
        $client->outsideTheTarget();

        try {
            $answer = $client->call('preflight', ['settings_on_stdin' => true, 'extensions' => $extensions], 300, $env);
        } finally {
            $client->finish();
        }

        if ($input->getOption('json') === true || ($answer['ok'] ?? false) !== true) {
            $exit = $this->show($answer, $input, $output);

            return $exit === Command::SUCCESS && ($answer['ready'] ?? false) !== true ? Command::FAILURE : $exit;
        }

        foreach (['refusals' => '<error>Would stop the installation:</error>', 'findings' => '<comment>For the owner (would not stop it):</comment>'] as $key => $heading) {
            $items = is_array($answer[$key] ?? null) ? $answer[$key] : [];

            if ($items !== []) {
                $output->writeln($heading);

                foreach ($items as $item) {
                    $output->writeln('- '.(is_scalar($item) ? (string) $item : ''));
                }
            }
        }

        $output->writeln('What the target has:');

        foreach (is_array($answer['facts'] ?? null) ? $answer['facts'] : [] as $name => $value) {
            $output->writeln('  '.str_pad((string) $name, 16).(is_scalar($value) || $value === null ? var_export($value, true) : json_encode($value, JSON_UNESCAPED_SLASHES)));
        }

        $output->writeln(($answer['ready'] ?? false) === true ? '<info>'.$answer['summary'].'</info>' : '<error>'.($answer['summary'] ?? 'Not ready.').'</error>');

        return ($answer['ready'] ?? false) === true ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Removes what was sent and not used (the settings copy above all),
     * whatever happened, then the helper.
     *
     * @param  list<string>  $sent
     */
    private function discard(Client $client, array $sent): void
    {
        foreach ($sent as $name) {
            try {
                $client->call('discard', ['name' => $name]);
            } catch (Throwable) {
                // Swept under the lock by the next operation (Release\Remote\Leftovers).
            }
        }

        $client->finish();
    }
}
