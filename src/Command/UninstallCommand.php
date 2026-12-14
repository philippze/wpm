<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class UninstallCommand extends Command
{
    protected static $defaultName = 'uninstall';

    protected static $defaultDescription = 'Remove a wpm-managed plugin or theme.';

    protected function configure(): void
    {
        $this
            ->setName('uninstall')
            ->addArgument('type', InputArgument::REQUIRED, 'Package type: plugin or theme.')
            ->addArgument('names', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'Package name(s) to remove.')
            ->setHelp('Removes files only for plugins or themes managed by wpm from the WordPress tree under web/.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('The uninstall command is not yet implemented.');

        return Command::FAILURE;
    }
}