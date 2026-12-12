<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Operation\Journal;
use Release\Operation\Recovery;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'recover', description: 'Say what is safe after an interrupted operation, from its journal (changes nothing)')]
final class RecoverCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('journal', null, InputOption::VALUE_REQUIRED, 'The journal file to read')
            ->setHelp(<<<'HELP'
                Reads an operation journal and says what is safe, failing closed. For
                now it reads a journal file given to it and changes nothing; reading a
                target's journal on the host, and finishing what is safe to finish,
                wait for the hosting work. Exits 0 only when nothing needs doing.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = $input->getOption('journal');

        if (! is_string($file)) {
            $output->writeln('<error>Give --journal.</error>');

            return Command::INVALID;
        }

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
