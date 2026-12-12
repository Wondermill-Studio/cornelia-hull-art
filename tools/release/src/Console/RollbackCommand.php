<?php

declare(strict_types=1);

namespace Release\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'rollback', description: 'Go back to a release still on the target, by code alone, where the migrations since allow it')]
final class RollbackCommand extends RemoteCommand
{
    protected function configure(): void
    {
        $this->addTarget()
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'The release to go back to (its name, as status lists it)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $to = $input->getOption('to');

        if (! is_string($to)) {
            $output->writeln('<error>Give --to.</error>');

            return Command::INVALID;
        }

        $client = $this->client($input, $output);

        try {
            $answer = $client->call('rollback', ['to' => $to]);
        } finally {
            $client->finish();
        }

        return $this->show($answer, $input, $output);
    }
}
