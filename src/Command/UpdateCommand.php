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
use Wpm\Lock\LockFile;
use Wpm\Manifest\Manifest;
use Wpm\Manifest\ManifestFile;
use Wpm\Package\PackageType;
use Wpm\Service\CoreInstaller;
use Wpm\Service\PackageInstaller;
use Wpm\Service\ZipPackageInstaller;

#[AsCommand(name: 'update', description: 'Update WordPress core, plugins, and themes.')]
final class UpdateCommand extends Command
{
    public function __construct(private readonly string $projectDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('update')
            ->addArgument('type', InputArgument::OPTIONAL, 'Package type: core, plugin, or theme.')
            ->addArgument('names', InputArgument::IS_ARRAY, 'Package name(s) to update.')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing package files without prompting.')
            ->setHelp(<<<'HELP'
                Updates wpm-managed WordPress core, plugins, and themes within the constraints in wpackage.json. The manifest is not changed; resolved versions and package hashes are recorded in wpackage-lock.json.

                Usage:
                  wpm update
                  wpm update core
                  wpm update plugin <name> [<name>...]
                  wpm update theme <name> [<name>...]
                  wpm update <file>.zip

                Pass a local ZIP archive to install or replace a plugin or theme. An optional package name before the ZIP path is only a safety check against the ZIP directory name.
                With no package type, all managed packages are updated. Local changes to package files require confirmation before they are overwritten; use --force to skip the confirmation.
                ZIP-managed plugins and themes are updated from production automatically when production.ssh is configured.
                WordPress files are under web/. A core update may require a separate WordPress database update.

                Examples:
                  wpm update
                  wpm update core
                  wpm update plugin akismet
                  wpm update theme twentytwentyfive
                  wpm update plugin my-plugin ./downloads/my-plugin.zip
                HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $type = $input->getArgument('type');
        $names = $input->getArgument('names');
        $force = $input->getOption('force');
        $helper = $this->getHelper('question');
        $confirmOverwrite = function (string $question) use ($helper, $input, $output): bool {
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
            if ($names !== []) {
                $output->writeln('<error>Specify one ZIP archive. To verify the package name, use wpm update plugin|theme <name> <file>.zip.</error>');

                return Command::FAILURE;
            }

            try {
                $successful = (new ZipPackageInstaller($this->projectDir))->installDetectingType(
                    [$type],
                    null,
                    $force,
                    $confirmOverwrite,
                    $output
                );
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

                return Command::FAILURE;
            }

            return $successful ? Command::SUCCESS : Command::FAILURE;
        }

        try {
            $manifestFile = new ManifestFile($this->projectDir);
            $manifest = $manifestFile->exists() ? $manifestFile->read() : null;
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }
        $productionSsh = $manifest?->production?->ssh;
        $skipZipPackages = $productionSsh !== null;

        if ($type === 'core') {
            if ($names !== []) {
                $output->writeln('<error>WordPress core does not accept package names.</error>');

                return Command::FAILURE;
            }

            return $this->updateCore($output) ? Command::SUCCESS : Command::FAILURE;
        }

        if ($type === 'plugin' || $type === 'theme') {
            $archives = [];
            $packageNames = [];
            foreach ($names as $name) {
                if (str_ends_with(strtolower($name), '.zip')) {
                    $archives[] = $name;
                } else {
                    $packageNames[] = $name;
                }
            }

            if ($archives !== []) {
                if (count($archives) !== 1 || count($packageNames) > 1) {
                    $output->writeln('<error>Specify one ZIP archive and at most one package name to verify it.</error>');

                    return Command::FAILURE;
                }

                try {
                    $successful = (new ZipPackageInstaller($this->projectDir))->install(
                        PackageType::from($type),
                        $archives,
                        $packageNames[0] ?? null,
                        $force,
                        $confirmOverwrite,
                        $output
                    );
                } catch (\Throwable $exception) {
                    $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

                    return Command::FAILURE;
                }

                return $successful ? Command::SUCCESS : Command::FAILURE;
            }

            $packageType = PackageType::from($type);
            $successful = $this->updatePackages($packageType, $names, $force, $confirmOverwrite, $output, $skipZipPackages);
            if ($productionSsh !== null && $manifest !== null) {
                $successful = $this->updateProductionZipPackages(
                    $manifest,
                    $productionSsh,
                    $packageType,
                    $names,
                    $force,
                    $confirmOverwrite,
                    $output
                ) && $successful;
            }

            return $successful ? Command::SUCCESS : Command::FAILURE;
        }

        if ($type !== null) {
            $output->writeln('<error>Package type must be core, plugin, or theme, or the path to a ZIP archive.</error>');

            return Command::FAILURE;
        }

        $successful = true;
        try {
            $lock = (new LockFile($this->projectDir))->read();
            if (is_array($lock['core'] ?? null)) {
                $successful = $this->updateCore($output);
            }
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));
            $successful = false;
        }

        foreach ([PackageType::Plugin, PackageType::Theme] as $packageType) {
            if (!$this->updatePackages($packageType, [], $force, $confirmOverwrite, $output, $skipZipPackages)) {
                $successful = false;
            }
        }
        if ($productionSsh !== null && $manifest !== null && !$this->updateProductionZipPackages(
            $manifest,
            $productionSsh,
            null,
            [],
            $force,
            $confirmOverwrite,
            $output
        )) {
            $successful = false;
        }

        return $successful ? Command::SUCCESS : Command::FAILURE;
    }

    private function updateCore(OutputInterface $output): bool
    {
        try {
            (new CoreInstaller($this->projectDir))->update($output);

            return true;
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }
    }

    private function updatePackages(
        PackageType $type,
        array $names,
        bool $force,
        callable $confirmOverwrite,
        OutputInterface $output,
        bool $skipZipPackages = false
    ): bool {
        try {
            return (new PackageInstaller($this->projectDir))->update(
                $type,
                $names,
                $force,
                $confirmOverwrite,
                $output,
                $skipZipPackages
            );
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }
    }

    private function updateProductionZipPackages(
        Manifest $manifest,
        string $productionSsh,
        ?PackageType $type,
        array $names,
        bool $force,
        callable $confirmOverwrite,
        OutputInterface $output
    ): bool {
        try {
            $lock = (new LockFile($this->projectDir))->read();
            $types = $type === null ? [PackageType::Plugin, PackageType::Theme] : [$type];
            $packages = [];
            foreach ($types as $packageType) {
                $section = $packageType->manifestSection();
                $manifestPackages = $manifest->{$section};
                $selectedNames = $type !== null && $names !== [] ? $names : array_keys($manifestPackages);
                foreach ($selectedNames as $name) {
                    $entry = $lock[$section][$name] ?? null;
                    if (!array_key_exists($name, $manifestPackages) || !is_array($entry) || ($entry['source'] ?? null) !== 'zip') {
                        continue;
                    }
                    $packages[] = [
                        'type' => $packageType,
                        'name' => $name,
                        'version' => is_string($entry['version'] ?? null) ? $entry['version'] : null,
                    ];
                }
            }

            return (new \Wpm\Service\ProductionZipUpdater($this->projectDir))->update(
                $packages,
                $productionSsh,
                $force,
                $confirmOverwrite,
                $output
            );
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }
    }
}