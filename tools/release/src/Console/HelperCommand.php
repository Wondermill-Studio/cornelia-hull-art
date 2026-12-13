<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Helper\Bundler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'helper', description: 'Write the host-side helper to a file and print its SHA-256 (to read it; operations send their own)')]
final class HelperCommand extends Command
{
    public function __construct(private readonly string $repository)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'Where to write it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = (string) $input->getArgument('file');
        $output->writeln((new Bundler($this->repository.'/tools/release'))->write($file).'  '.$file);

        return Command::SUCCESS;
    }
}
