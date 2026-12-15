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
use Wpm\Service\CoreInstaller;
use Wpm\Service\PackageInstaller;

#[AsCommand(name: 'install', description: 'Install WordPress core, plugins, and themes.')]
final class InstallCommand extends Command
{
    public function __construct(private readonly string $projectDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('install')
            ->addArgument('type', InputArgument::OPTIONAL, 'Package type: core, plugin, or theme.')
            ->addArgument('names', InputArgument::IS_ARRAY, 'Package name(s), optionally followed by @version.')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing package files without prompting.')
            ->setHelp(
                'Installs packages from the wpackage.json manifest, or adds the specified packages. '
                . 'Use `wpm install core [<constraint>]` for WordPress core, or `wpm install plugin|theme <name>[@<constraint>] [<name>…]`. '
                . 'Package files are synchronized into web/wp-content/; local changes require confirmation unless --force is used.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $type = $input->getArgument('type');
        if ($type === 'plugin' || $type === 'theme') {
            $helper = $this->getHelper('question');
            $confirmOverwrite = function (string $name, array $_differences, bool $_unverifiable) use ($helper, $input, $output): bool {
                if (!$input->isInteractive()) {
                    $output->writeln('Run interactively to confirm, or use --force to overwrite.');

                    return false;
                }

                return $helper->ask(
                    $input,
                    $output,
                    new ConfirmationQuestion(sprintf('Overwrite %s? [y/N] ', $name), false)
                );
            };

            try {
                $successful = (new PackageInstaller($this->projectDir))->install(
                    PackageType::from($type),
                    $input->getArgument('names'),
                    $input->getOption('force'),
                    $confirmOverwrite,
                    $output
                );
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

                return Command::FAILURE;
            }

            return $successful ? Command::SUCCESS : Command::FAILURE;
        }

        if ($type !== 'core') {
            $output->writeln('The install command is not yet implemented.');

            return Command::FAILURE;
        }

        $constraints = $input->getArgument('names');
        if (count($constraints) > 1) {
            $output->writeln('<error>Only one version constraint can be specified for WordPress core.</error>');

            return Command::FAILURE;
        }

        try {
            (new CoreInstaller($this->projectDir))->install($constraints[0] ?? null, $output);
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}