<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Artifact\Inspector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'deploy', description: 'Carry out a plan on its target, refusing a target not in the state the plan expected')]
final class DeployCommand extends RemoteCommand
{
    protected function configure(): void
    {
        $this->addTarget()
            ->addArgument('archive', InputArgument::REQUIRED, 'The release the plan deploys (.tar.gz)')
            ->addOption('plan', null, InputOption::VALUE_REQUIRED, 'The plan file (release plan)')
            ->addOption('acknowledge-incompatible', null, InputOption::VALUE_NONE, 'The owner accepts a migration the release before cannot work with')
            ->setHelp(<<<'HELP'
                Checks the archive here against the plan's SHA-256, sends it, and runs
                the deploy on the target: prepare, gate, backup (when migrating),
                migrate, activate, check, reopen, each journalled. The target refuses
                if its name, settings, database mark, active release or migrations
                differ from the plan. After a failure, `recover` says what is safe.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $planFile = $input->getOption('plan');
        $plan = is_string($planFile) && is_file($planFile) ? json_decode((string) file_get_contents($planFile), true) : null;

        if (! is_array($plan) || ! is_array($plan['to'] ?? null) || ! is_string($plan['to']['sha256'] ?? null)) {
            $output->writeln('<error>Give --plan, a plan file written by `release plan`.</error>');

            return Command::INVALID;
        }

        $archive = (string) $input->getArgument('archive');
        $inspection = (new Inspector)->inspect($archive, $plan['to']['sha256']);

        if (! $inspection->passed()) {
            $output->writeln('<error>The archive is not the one planned, or does not pass inspection:</error>');

            foreach ($inspection->problems as $problem) {
                $output->writeln('- '.$problem);
            }

            return Command::FAILURE;
        }

        $client = $this->client($input, $output);

        if (($plan['target'] ?? null) !== $client->config->name) {
            $output->writeln(sprintf('<error>The plan is for %s; %s is %s.</error>', var_export($plan['target'] ?? null, true), $client->config->source, $client->config->name));

            return Command::FAILURE;
        }

        $name = basename($archive);

        try {
            $client->send($archive, $name);
            $answer = $client->call('deploy', ['plan' => $plan, 'archive' => $name, 'acknowledged' => $input->getOption('acknowledge-incompatible') === true]);
        } finally {
            try {
                $client->call('discard', ['name' => $name]);
            } catch (Throwable) {
                // Not needed by anything; the archive holds no secret.
            }

            $client->finish();
        }

        return $this->show($answer, $input, $output);
    }
}
