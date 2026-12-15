<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'uninstall', description: 'Remove wpm-managed plugins or themes (not yet implemented).')]
final class UninstallCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('uninstall')
            ->addArgument('type', InputArgument::REQUIRED, 'Package type: plugin or theme.')
            ->addArgument('names', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'Package name(s) to remove.')
            ->setHelp(<<<'HELP'
                Not yet implemented.

                The planned command will remove files only for plugins or themes managed by wpm from the WordPress tree under web/. It will not deactivate packages or change the WordPress database.

                Usage:
                  wpm uninstall plugin <name> [<name>...]
                  wpm uninstall theme <name> [<name>...]
                HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('The uninstall command is not yet implemented.');

        return Command::FAILURE;
    }
}