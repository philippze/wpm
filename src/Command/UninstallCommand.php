<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Wpm\Package\PackageType;
use Wpm\Service\PackageUninstaller;

#[AsCommand(name: 'uninstall', description: 'Remove wpm-managed plugins or themes.')]
final class UninstallCommand extends Command
{
    public function __construct(private readonly string $projectDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('uninstall')
            ->addArgument('type', InputArgument::REQUIRED, 'Package type: plugin or theme.')
            ->addArgument('names', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'Package name(s) to remove.')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Remove changed or active package files without prompting.')
            ->setHelp(<<<'HELP'
                Removes managed plugins or themes from wpackage.json, wpackage-lock.json, Composer files when applicable, and web/.

                Changed files require confirmation. An active plugin requires confirmation, and removing the active theme or its parent requires --force. wpm does not deactivate packages or change the WordPress database. The lock file records removals so a later bare `wpm install` can remove the package on another machine.

                Usage:
                  wpm uninstall plugin <name> [<name>...]
                  wpm uninstall theme <name> [<name>...]

                Use --force to skip file-change and active-plugin confirmations or to remove an active theme.
                HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $type = PackageType::tryFrom(strtolower($input->getArgument('type')));
        if ($type === null) {
            $output->writeln('<error>Package type must be plugin or theme.</error>');

            return Command::FAILURE;
        }

        $helper = $this->getHelper('question');
        $confirm = function (string $question) use ($helper, $input, $output): bool {
            if (!$input->isInteractive()) {
                $output->writeln('Run interactively to confirm, or use --force to remove the package.');

                return false;
            }

            return $helper->ask($input, $output, new ConfirmationQuestion($question . ' [y/N] ', false));
        };

        $uninstaller = new PackageUninstaller($this->projectDir);
        $successful = true;
        foreach ($input->getArgument('names') as $name) {
            try {
                $uninstaller->uninstall($type, $name, $input->getOption('force'), $confirm, $output);
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s: %s</error>', $name, $exception->getMessage()));
                $successful = false;
            }
        }

        if ($successful) {
            $output->writeln('All packages uninstalled successfully.');
        } else {
            $output->writeln('One or more packages could not be uninstalled.');
        }

        return $successful ? Command::SUCCESS : Command::FAILURE;
    }
}