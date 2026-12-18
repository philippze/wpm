<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\HelpCommand as SymfonyHelpCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class HelpCommand extends SymfonyHelpCommand
{
    private bool $hasExplicitCommand = false;

    public function setCommand(Command $command): void
    {
        $this->hasExplicitCommand = true;
        parent::setCommand($command);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (
            !$this->hasExplicitCommand
            && $input->getArgument('command_name') === 'help'
            && $input->getOption('format') === 'txt'
        ) {
            $output->writeln(<<<'HELP'
                <info>WordPress Package Manager</info>

                Manage WordPress core, plugins, and themes from Composer packages or local ZIP archives while keeping the classic WordPress file tree in web/.
                wpm manages files only: it does not activate plugins or themes and does not change the WordPress database.

                <comment>Usage:</comment>
                  wpm <command> [arguments] [options]

                <comment>Available commands:</comment>
                  init                                      Create a manifest, require wp-cli, and route HTTP requests to web/.
                  import plugin|theme <name> [<name>...]    Register existing package directories with wpm.
                  install                                   Restore web/ from composer.lock and wpackage-lock.json.
                  install core [<constraint>]              Install or adopt WordPress core.
                  install plugin|theme <name>[@<constraint>] [<name>...]
                                                            Install Composer packages or local ZIP archives.
                  uninstall plugin|theme <name> [<name>...] Remove managed packages and record removals in the lock file.
                  update [core|plugin|theme [<name>...]]    Update managed packages within manifest constraints.
                  update plugin|theme [<name>] <file.zip>   Install or replace a package from a ZIP archive.
                  wp <wp-cli arguments...>                  Run wp-cli from the project directory using web/ by default.
                  help [<command>]                         Show this overview or detailed command help.

                <comment>Project files:</comment>
                  wpackage.json       Declared package constraints and optional production settings.
                  wpackage-lock.json  Resolved package versions and managed-file hashes.
                  composer.json       Composer project requirements.
                  vendor/             Composer-installed package sources.
                  web/                Classic WordPress file tree.

                <comment>Environment:</comment>
                  WPM_COMPOSER       Optional path to the Composer executable (shell aliases are not available).
                                     Composer is looked up in PATH first, then WPM_COMPOSER, then production.composer.
                  WPM_SSH            Optional path to the SSH executable (defaults to ssh).

                When production.ssh is configured, wpm update retrieves ZIP-managed plugin and theme updates from the production server.
                A bare `wpm install` applies removals recorded by `wpm uninstall` on other machines.

                <comment>Examples:</comment>
                  wpm init
                  wpm install
                  wpm import plugin updraftplus
                  wpm install core
                  wpm install plugin akismet@^5.3
                  wpm install plugin ./downloads/premium-plugin.zip
                  wpm install theme twentytwentyfive
                  wpm update
                  wpm update plugin akismet
                  wpm update plugin premium-plugin ./downloads/premium-plugin.zip
                  wpm wp plugin list
                  wpm help install

                Run <info>wpm help <command></info> for command-specific usage and options.
                HELP
            );

            return Command::SUCCESS;
        }

        try {
            return parent::execute($input, $output);
        } finally {
            $this->hasExplicitCommand = false;
        }
    }
}