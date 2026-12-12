<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Deploy\Client;
use Release\Deploy\TargetConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** What the commands that reach a target share: the target argument, the client, and how an answer is shown. */
abstract class RemoteCommand extends Command
{
    public function __construct(protected readonly string $repository)
    {
        parent::__construct();
    }

    protected function addTarget(): static
    {
        return $this
            ->addArgument('target', InputArgument::REQUIRED, 'The target: a name under tools/release/targets/, or a settings file')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the helper\'s whole answer as JSON');
    }

    protected function client(InputInterface $input, OutputInterface $output): Client
    {
        $config = TargetConfig::resolve((string) $input->getArgument('target'), $this->toolRoot());

        return new Client($config, $config->connect(), $this->toolRoot(), function (string $line) use ($output) {
            $output->writeln('<comment>'.$line.'</comment>', OutputInterface::VERBOSITY_NORMAL);
        });
    }

    protected function toolRoot(): string
    {
        return $this->repository.'/tools/release';
    }

    /** @param array<string, mixed> $answer */
    protected function show(array $answer, InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('json') === true) {
            $output->writeln((string) json_encode($answer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        if (($answer['ok'] ?? false) !== true) {
            $output->writeln(($answer['refused'] ?? false) === true ? '<error>Refused.</error>' : '<error>Failed.</error>');
            $output->writeln((string) ($answer['error'] ?? 'No reason given.'));

            return Command::FAILURE;
        }

        if (is_string($answer['summary'] ?? null)) {
            $output->writeln('<info>'.$answer['summary'].'</info>');
        }

        return Command::SUCCESS;
    }
}
