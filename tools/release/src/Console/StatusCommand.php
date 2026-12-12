<?php

declare(strict_types=1);

namespace Release\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'status', description: 'What a target holds: releases, gate, lock, journal, migrations, backups (changes nothing)')]
final class StatusCommand extends RemoteCommand
{
    protected function configure(): void
    {
        $this->addTarget();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $client = $this->client($input, $output);

        try {
            $answer = $client->call('status');
        } finally {
            $client->finish();
        }

        if ($input->getOption('json') === true || ($answer['ok'] ?? false) !== true) {
            return $this->show($answer, $input, $output);
        }

        $line = fn (string $label, mixed $value) => $output->writeln(str_pad($label, 16).(is_scalar($value) || $value === null ? var_export($value, true) : json_encode($value, JSON_UNESCAPED_SLASHES)));
        $line('target', $answer['target'] ?? null);
        $line('installed', $answer['installed'] ?? null);
        $line('php', $answer['php'] ?? null);

        if (($answer['installed'] ?? false) === true) {
            $database = is_array($answer['database'] ?? null) ? $answer['database'] : [];
            $line('current', $answer['current'] ?? null);
            $line('releases', $answer['releases'] ?? null);
            $line('gate closed', $answer['gate_closed'] ?? null);
            $line('lock', $answer['lock'] ?? null);
            $line('settings say', $answer['settings_target'] ?? null);
            $line('database mark', $database['marked_as'] ?? ($database['error'] ?? null));
            $line('migrations run', is_array($database['applied'] ?? null) ? count($database['applied']) : null);
            $line('recovery', is_array($answer['recovery'] ?? null) ? ($answer['recovery']['verdict'] ?? null) : null);
            $line('recovery key', $answer['recovery_key'] ?? null);
            $line('backups', $answer['backups'] ?? null);
            $line('unfinished sets', $answer['unfinished_backups'] ?? null);
            $line('leftovers', $answer['leftovers'] ?? null);
            $line('.env.previous', $answer['settings_previous'] ?? null);
        }

        $client = is_array($answer['dump_client'] ?? null) ? $answer['dump_client'] : [];
        $line('dump client', ($client['problem'] ?? null) === null ? ($client['path'] ?? null).' ('.($client['version'] ?? '?').')' : 'MISSING: '.$client['problem']);
        $line('disk free', $answer['disk_free_bytes'] ?? null);

        return Command::SUCCESS;
    }
}
