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
            ->addOption('resolve', null, InputOption::VALUE_REQUIRED, 'The owner\'s decision on a verdict recovery leaves to them: the verdict being resolved (it must still be the journal\'s), with --serve')
            ->addOption('serve', null, InputOption::VALUE_REQUIRED, 'With --resolve: the release the owner asserts the database is fit for, which is to serve')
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

                The owner settles those with --resolve=<verdict> --serve=<release>,
                after looking into the target and doing what the database needed (a
                restore, say). It asserts, in the journal and in so many words, that
                the database is fit for that release; the release is then made
                current, checked, and writes reopen only if the checks pass. The
                database itself is never touched. A journal that cannot be read is
                kept aside and a new one begun.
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

        $resolve = $input->getOption('resolve');
        $serve = $input->getOption('serve');

        if (is_string($resolve) !== is_string($serve) || (is_string($resolve) && $input->getOption('apply') === true)) {
            $output->writeln('<error>--resolve and --serve go together, without --apply.</error>');

            return Command::INVALID;
        }

        $client = $this->client($input, $output);

        try {
            $answer = is_string($resolve)
                ? $client->call('resolve', ['verdict' => $resolve, 'serve' => $serve])
                : $client->call('recover', ['apply' => $input->getOption('apply') === true]);
        } finally {
            $client->finish();
        }

        if (is_string($resolve)) {
            if (is_string($answer['asserted'] ?? null)) {
                $output->writeln('Recorded: '.$answer['asserted']);
            }

            return $this->show($answer, $input, $output);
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
