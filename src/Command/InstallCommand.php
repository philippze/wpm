<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class InstallCommand extends Command
{
    protected static $defaultName = 'install';

    protected static $defaultDescription = 'Install WordPress core, plugins, and themes.';

    protected function configure(): void
    {
        $this
            ->setName('install')
            ->addArgument('type', InputArgument::OPTIONAL, 'Package type: core, plugin, or theme.')
            ->addArgument('names', InputArgument::IS_ARRAY, 'Package name(s), optionally followed by @version.')
            ->setHelp(
                'Installs packages from the wpackage.json manifest, or adds the specified packages. '
                . 'WordPress files are intended for the classic directory tree under web/.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('The install command is not yet implemented.');

        return Command::FAILURE;
    }
}