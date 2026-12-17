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
use Wpm\Service\ProjectInstaller;
use Wpm\Service\ZipPackageInstaller;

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
            ->setHelp(<<<'HELP'
                Installs WordPress core, plugins, and themes using Composer. Package files are copied into the classic WordPress tree under web/.

                Usage:
                  wpm install
                  wpm install core [<constraint>]
                  wpm install plugin <name>[@<constraint>] [<name>...]
                  wpm install theme <name>[@<constraint>] [<name>...]
                  wpm install <file>.zip [<file>.zip...]

                Plugin and theme packages may also be installed from a local ZIP archive. ZIP-installed files are not ignored by Git and should be committed.
                If no constraint is supplied for a plugin or theme, * is used. Constraints are recorded in wpackage.json; resolved versions are recorded in wpackage-lock.json.
                Existing managed files are checked for local changes before they are overwritten. Use --force to skip the confirmation.
                A bare `wpm install` restores the state recorded in composer.lock and wpackage-lock.json, e.g. after `git clone` or `git pull` on a server.
                It runs `composer install`, copies changed Composer packages into web/, and only checks the hashes of file-managed packages.
                It never resolves new versions and never changes wpackage.json or wpackage-lock.json.

                Examples:
                  wpm install
                  wpm install core
                  wpm install core ^6.9
                  wpm install plugin akismet
                  wpm install plugin akismet@^5.3
                  wpm install plugin ./downloads/premium-plugin.zip
                  wpm install ./downloads/premium-plugin.zip
                  wpm install theme twentytwentyfive
                HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $type = $input->getArgument('type');
        $helper = $this->getHelper('question');
        $confirm = function (string $question) use ($helper, $input, $output): bool {
            if (!$input->isInteractive()) {
                $output->writeln('Run interactively to confirm, or use --force to overwrite.');

                return false;
            }

            return $helper->ask(
                $input,
                $output,
                new ConfirmationQuestion($question . ' [y/N] ', false)
            );
        };

        if ($type !== null && str_ends_with(strtolower($type), '.zip')) {
            $archives = [$type, ...$input->getArgument('names')];
            foreach ($archives as $archive) {
                if (!str_ends_with(strtolower($archive), '.zip')) {
                    $output->writeln('<error>Without a package type, only ZIP archives can be installed. Use wpm install plugin|theme <name>.</error>');

                    return Command::FAILURE;
                }
            }

            try {
                $successful = (new ZipPackageInstaller($this->projectDir))->installDetectingType(
                    $archives,
                    null,
                    $input->getOption('force'),
                    $confirm,
                    $output
                );
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

                return Command::FAILURE;
            }

            return $successful ? Command::SUCCESS : Command::FAILURE;
        }

        if ($type === 'plugin' || $type === 'theme') {
            $composerSpecifications = [];
            $archives = [];
            foreach ($input->getArgument('names') as $specification) {
                if (str_ends_with(strtolower($specification), '.zip')) {
                    $archives[] = $specification;
                } else {
                    $composerSpecifications[] = $specification;
                }
            }

            $successful = true;
            if ($composerSpecifications !== [] || $archives === []) {
                try {
                    $successful = (new PackageInstaller($this->projectDir))->install(
                        PackageType::from($type),
                        $composerSpecifications,
                        $input->getOption('force'),
                        $confirm,
                        $output
                    );
                } catch (\Throwable $exception) {
                    $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

                    return Command::FAILURE;
                }
            }

            if ($archives !== []) {
                try {
                    $successful = (new ZipPackageInstaller($this->projectDir))->install(
                        PackageType::from($type),
                        $archives,
                        null,
                        $input->getOption('force'),
                        $confirm,
                        $output
                    ) && $successful;
                } catch (\Throwable $exception) {
                    $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

                    return Command::FAILURE;
                }
            }

            return $successful ? Command::SUCCESS : Command::FAILURE;
        }

        if ($type === null) {
            try {
                $successful = (new ProjectInstaller($this->projectDir))->install(
                    $input->getOption('force'),
                    $confirm,
                    $output
                );
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

                return Command::FAILURE;
            }

            return $successful ? Command::SUCCESS : Command::FAILURE;
        }

        if ($type !== 'core') {
            $output->writeln(sprintf(
                '<error>Unknown package type "%s". Use core, plugin, theme, or the path to a ZIP archive.</error>',
                $type
            ));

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