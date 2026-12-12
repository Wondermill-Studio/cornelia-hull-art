<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Operation\Journal;
use Release\Operation\Recovery;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'recover', description: 'Say what is safe after an interrupted operation; with --apply, finish only what needs no judgement')]
final class RecoverCommand extends RemoteCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('target', InputArgument::OPTIONAL, 'The target whose journal to read (or give --journal)')
            ->addOption('journal', null, InputOption::VALUE_REQUIRED, 'A journal file here to read instead (changes nothing)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'On the target: reopen when safe, run the checks of a switched release, reconcile a switch whose end is unknown')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the helper\'s whole answer as JSON')
            ->setHelp(<<<'HELP'
                Reads the operation journal and says what is safe, failing closed.
                With --apply on a target it completes only what needs no judgement:
                it reopens a paused site whose database was not touched, runs the
                checks of a release that was switched but not checked (reopening only
                if they pass), and settles a switch whose end is unknown by reading
                the pointer. A migration that began and did not finish, a database
                ahead of its release, or a damaged journal leave writes paused for
                the owner. Exits 0 only when nothing is left to do.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = $input->getOption('journal');

        if (is_string($file)) {
            return $this->fromFile($file, $output);
        }

        if (! is_string($input->getArgument('target'))) {
            $output->writeln('<error>Give a target, or --journal.</error>');

            return Command::INVALID;
        }

        $client = $this->client($input, $output);

        try {
            $answer = $client->call('recover', ['apply' => $input->getOption('apply') === true]);
        } finally {
            $client->finish();
        }

        if ($this->show($answer, $input, $output) !== Command::SUCCESS) {
            return Command::FAILURE;
        }

        foreach (is_array($answer['done'] ?? null) ? $answer['done'] : [] as $done) {
            $output->writeln('- '.$done);
        }

        $final = is_array($answer['after'] ?? null) ? $answer['after'] : (is_array($answer['before'] ?? null) ? $answer['before'] : []);

        return in_array($final['verdict'] ?? null, [Recovery::CLEAN, Recovery::NOTHING_CHANGED], true) ? Command::SUCCESS : Command::FAILURE;
    }

    private function fromFile(string $file, OutputInterface $output): int
    {
        try {
            $assessment = (new Recovery)->assess((new Journal($file))->read());
        } catch (RuntimeException $error) {
            $output->writeln('<error>'.$error->getMessage().' Writes stay paused; the owner decides.</error>');

            return Command::FAILURE;
        }

        $output->writeln('operation  '.($assessment['operation'] ?? '-'));
        $output->writeln('verdict    '.$assessment['verdict']);
        $output->writeln($assessment['explanation']);

        return in_array($assessment['verdict'], [Recovery::CLEAN, Recovery::NOTHING_CHANGED], true) ? Command::SUCCESS : Command::FAILURE;
    }
}
