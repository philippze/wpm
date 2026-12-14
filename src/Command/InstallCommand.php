<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Wpm\Service\CoreInstaller;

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
            ->addArgument('names', InputArgument::IS_ARRAY, 'Package name(s), or one Composer version constraint for core.')
            ->setHelp(
                'Installs packages from the wpackage.json manifest, or adds the specified packages. '
                . 'Use `wpm install core [<constraint>]` to install WordPress core in the classic directory tree under web/.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getArgument('type') !== 'core') {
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