<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class InitCommand extends Command
{
    protected static $defaultName = 'init';

    protected static $defaultDescription = 'Initialize a wpm project.';

    protected function configure(): void
    {
        $this
            ->setName('init')
            ->setHelp('Creates a wpackage.json manifest in the current directory.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('The init command is not yet implemented.');

        return Command::FAILURE;
    }
}