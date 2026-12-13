<?php

declare(strict_types=1);

namespace Release\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'settings', description: 'Change an installed target\'s settings, writes paused; put back if the checks fail')]
final class SettingsCommand extends RemoteCommand
{
    protected function configure(): void
    {
        $this->addTarget()
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'The target\'s whole new settings (for example from doppler secrets download); sent, never printed')
            ->setHelp(<<<'HELP'
                Replaces the target's settings (shared/.env) with the file given, with
                writes paused: the file must name the same target (SITE_TARGET), keep
                the same APP_KEY (changing it is refused) and the website's host
                (APP_URL). The file in use is kept as shared/.env.previous. The active
                release's caches are rebuilt and its checks run; if they fail, the
                previous settings are put back and the site reopens on them. Only the
                names of the settings that changed are printed, never a value.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $env = $input->getOption('env-file');

        if (! is_string($env) || ! is_file($env)) {
            $output->writeln('<error>Give --env-file (a readable file).</error>');

            return Command::INVALID;
        }

        $client = $this->client($input, $output);
        $name = 'settings-'.bin2hex(random_bytes(6)).'.env';

        try {
            $client->send($env, $name);
            $answer = $client->call('settings', ['env' => $name]);
        } finally {
            try {
                $client->call('discard', ['name' => $name]);
            } catch (Throwable) {
                // Swept under the lock by the next operation.
            }

            $client->finish();
        }

        $exit = $this->show($answer, $input, $output);

        if ($exit === Command::SUCCESS && is_array($answer['changed'] ?? null)) {
            $output->writeln('Changed: '.($answer['changed'] === [] ? 'nothing' : implode(', ', array_map(fn (mixed $n) => is_scalar($n) ? (string) $n : '', $answer['changed']))));
        }

        return $exit;
    }
}
