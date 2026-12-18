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
use Wpm\Service\PackageImporter;
use Wpm\Service\PackageInstaller;

#[AsCommand(name: 'import', description: 'Adopt existing plugin or theme directories through Composer when available.')]
final class ImportCommand extends Command
{
    public function __construct(private readonly string $projectDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('import')
            ->addArgument('type', InputArgument::OPTIONAL, 'Package type: plugin or theme.')
            ->addArgument('names', InputArgument::IS_ARRAY, 'Existing package directory name(s).')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Skip bulk confirmation and accept local package files.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List unmanaged packages without importing them.')
            ->setHelp(<<<'HELP'
                Adopts existing plugin or theme directories through Composer when available, and registers unavailable packages as local files.

                Usage:
                  wpm import
                  wpm import --dry-run
                  wpm import [plugin|theme]
                  wpm import plugin <name> [<name>...]
                  wpm import theme <name> [<name>...]

                With no package names, wpm discovers unmanaged directories in web/wp-content/plugins and web/wp-content/themes. It first tries to adopt each Composer-compatible package through Composer; packages not available through Composer or with an incompatible name are registered as local files. Use --dry-run to list candidates without changing anything. Use --force to accept the candidate list without confirmation; it does not skip confirmation before overwriting changed Composer-managed files.
                Packages registered as local files have their current version and hash recorded, and the manifest defaults to * when no constraint is present.
                Re-importing local files is allowed. If the files differ from the previous import, wpm asks before adopting the current state; use --force to accept it without prompting.

                Examples:
                  wpm import plugin updraftplus
                  wpm import theme my-theme
                  wpm import plugin one-plugin another-plugin --force
                HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $typeArgument = $input->getArgument('type');
        $type = $typeArgument === null ? null : PackageType::tryFrom($typeArgument);
        if ($typeArgument !== null && $type === null) {
            $output->writeln(sprintf('<error>Unknown package type "%s". Use plugin or theme.</error>', $input->getArgument('type')));

            return Command::FAILURE;
        }

        $names = $input->getArgument('names');
        if ($input->getOption('dry-run') && $names !== []) {
            $output->writeln('<error>Use --dry-run with wpm import or wpm import plugin|theme, without package names.</error>');

            return Command::FAILURE;
        }

        $helper = $this->getHelper('question');
        $confirm = function (string $question) use ($helper, $input, $output): bool {
            if (!$input->isInteractive()) {
                $output->writeln('Run interactively to confirm, or use --force to accept the current files.');

                return false;
            }

            return $helper->ask(
                $input,
                $output,
                new ConfirmationQuestion($question . ' [y/N] ', false)
            );
        };

        $importer = new PackageImporter($this->projectDir);
        if ($names === []) {
            try {
                $discovered = $importer->discoverUnmanaged($type, $output);
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

                return Command::FAILURE;
            }

            $packageCount = array_sum(array_map('count', $discovered));
            if ($packageCount === 0) {
                $output->writeln(sprintf('No unmanaged %s packages found.', $type?->value ?? 'plugin or theme'));
                if ($input->getOption('dry-run')) {
                    $output->writeln('Dry run complete; no files were changed.');
                }

                return Command::SUCCESS;
            }

            foreach ($discovered as $packageType => $packageNames) {
                foreach ($packageNames as $name) {
                    $output->writeln(sprintf('Found %s %s in web/wp-content/%s/%s.', $packageType, $name, $packageType === 'plugin' ? 'plugins' : 'themes', $name));
                }
            }

            if ($input->getOption('dry-run')) {
                $output->writeln('Composer packages will be installed through Composer when available. Packages not available through Composer will be registered as local files. No files were changed.');

                return Command::SUCCESS;
            }

            if (!$input->getOption('force')) {
                if (!$input->isInteractive()) {
                    $output->writeln('Run interactively to confirm, or use --force to import all packages.');

                    return Command::FAILURE;
                }

                if (!$helper->ask(
                    $input,
                    $output,
                    new ConfirmationQuestion(sprintf('Import all %d unmanaged packages?', $packageCount) . ' [y/N] ', false)
                )) {
                    $output->writeln('Import declined; no files were changed.');

                    return Command::SUCCESS;
                }
            }

            $successful = true;
            $localPackages = [];
            $packageInstaller = new PackageInstaller($this->projectDir);
            foreach ($discovered as $packageType => $packageNames) {
                $packageTypeEnum = PackageType::from($packageType);
                if ($packageNames === []) {
                    continue;
                }
                foreach ($packageNames as $name) {
                    if (preg_match('/^[a-z0-9][a-z0-9._-]*$/', $name) === 1 && !str_contains($name, '..')) {
                        $adoption = $packageInstaller->adoptExisting(
                            $packageTypeEnum,
                            $name,
                            false,
                            $confirm,
                            $output
                        );
                        if ($adoption === PackageInstaller::ADOPTED) {
                            continue;
                        }
                        if ($adoption === PackageInstaller::FAILED) {
                            $successful = false;
                            continue;
                        }
                    }

                    $localPackages[$packageType][] = $name;
                }
            }

            foreach ($localPackages as $packageType => $packageNames) {
                $successful = $importer->import(
                    PackageType::from($packageType),
                    $packageNames,
                    $input->getOption('force'),
                    $confirm,
                    $output
                ) && $successful;
            }

            return $successful ? Command::SUCCESS : Command::FAILURE;
        }

        try {
            $successful = $importer->import(
                $type,
                $names,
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
}