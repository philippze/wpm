<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class UpdateCommand extends Command
{
    protected static $defaultName = 'update';

    protected static $defaultDescription = 'Update WordPress core, plugins, and themes.';

    protected function configure(): void
    {
        $this
            ->setName('update')
            ->addArgument('type', InputArgument::OPTIONAL, 'Package type: core, plugin, or theme.')
            ->addArgument('names', InputArgument::IS_ARRAY, 'Package name(s) to update.')
            ->setHelp('Updates packages within the version constraints in wpackage.json. WordPress files are under web/.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('The update command is not yet implemented.');

        return Command::FAILURE;
    }
}