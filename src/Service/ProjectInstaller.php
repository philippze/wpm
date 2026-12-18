<?php

declare(strict_types=1);

namespace Wpm\Service;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Environment\PackageVersionReader;
use Wpm\Environment\WordPressDetector;
use Wpm\Infrastructure\Composer;
use Wpm\Infrastructure\FileChecksums;
use Wpm\Lock\LockFile;
use Wpm\Manifest\ManifestFile;
use Wpm\Package\PackageType;

/**
 * Restores the WordPress tree from the committed lock files (bare `wpm install`).
 * It never resolves versions and never writes wpackage.json or wpackage-lock.json.
 */
final class ProjectInstaller
{
    private readonly ManifestFile $manifestFile;
    private readonly LockFile $lockFile;
    private readonly Composer $composer;
    private readonly Filesystem $filesystem;
    private readonly FileChecksums $fileChecksums;
    private readonly PackageVersionReader $versionReader;
    private readonly WordPressDetector $wordpressDetector;
    private readonly MaintenanceMode $maintenanceMode;
    private readonly CoreInstaller $coreInstaller;
    private readonly ActivePackageChecker $activePackageChecker;

    public function __construct(private readonly string $projectDir)
    {
        $this->manifestFile = new ManifestFile($projectDir);
        $this->lockFile = new LockFile($projectDir);
        $this->composer = new Composer($projectDir);
        $this->filesystem = new Filesystem();
        $this->fileChecksums = new FileChecksums();
        $this->versionReader = new PackageVersionReader();
        $this->wordpressDetector = new WordPressDetector($projectDir);
        $this->maintenanceMode = new MaintenanceMode($this->filesystem);
        $this->coreInstaller = new CoreInstaller($projectDir);
        $this->activePackageChecker = new ActivePackageChecker($projectDir);
    }

    public function install(bool $force, callable $confirmOverwrite, OutputInterface $output): bool
    {
        if (!$this->manifestFile->exists()) {
            $output->writeln('<error>wpackage.json does not exist. Run wpm init first.</error>');

            return false;
        }

        try {
            $manifest = $this->manifestFile->read();
            $lock = $this->lockFile->read();
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }

        $successful = true;
        $coreEntry = is_array($lock['core']) && ($lock['core']['package'] ?? null) === CoreInstaller::PACKAGE
            ? $lock['core']
            : null;
        if ($coreEntry === null) {
            $output->writeln('<error>WordPress core is not recorded in wpackage-lock.json. Run `wpm install core` locally and commit the lock file.</error>');
            $successful = false;
        }

        $composerPackages = [];
        $filesPackages = [];
        $removedPackages = [];
        foreach (PackageType::cases() as $type) {
            $section = $type->manifestSection();
            foreach (array_keys($manifest->{$section}) as $name) {
                $entry = $lock[$section][$name] ?? null;
                if (!is_array($entry)) {
                    $output->writeln(sprintf(
                        '<error>%s %s is not recorded in wpackage-lock.json. Run `wpm install %s %s` locally and commit the lock file.</error>',
                        ucfirst($type->value),
                        $name,
                        $type->value,
                        $name
                    ));
                    $successful = false;
                    continue;
                }
                if (!$this->isValidName($name)) {
                    $output->writeln(sprintf('<error>"%s" is not a valid %s directory name.</error>', $name, $type->value));
                    $successful = false;
                    continue;
                }

                if (LockFile::isFilesSource($entry)) {
                    $filesPackages[] = [$type, $name, $entry];
                } else {
                    $composerPackages[] = [$type, $name, $entry];
                }
            }

            foreach ($this->lockFile->tombstones()[$section] as $name => $entry) {
                if (array_key_exists($name, $manifest->{$section})) {
                    continue;
                }

                $removedPackages[] = [$type, $name, is_array($entry) ? $entry : []];
            }
        }

        if ($coreEntry !== null || $composerPackages !== []) {
            try {
                $this->composer->run(['install', '--no-interaction', '--no-progress'], $output);
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));
                $output->writeln('No files were copied into web/.');

                return false;
            }
        }

        $webDir = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web';
        $operations = [];
        $previousCoreVersion = $this->wordpressDetector->detectVersion();
        $coreVersion = null;

        if ($coreEntry !== null) {
            try {
                $coreVersion = $this->planCore($coreEntry, $previousCoreVersion, $webDir, $operations, $output);
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>WordPress core: %s</error>', $exception->getMessage()));
                $successful = false;
            }
        }

        foreach ($composerPackages as [$type, $name, $entry]) {
            try {
                $this->planComposerPackage($type, $name, $entry, $webDir, $force, $confirmOverwrite, $operations, $output);
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s: %s</error>', $name, $exception->getMessage()));
                $successful = false;
            }
        }

        foreach ($filesPackages as [$type, $name, $entry]) {
            if (!$this->checkFilesPackage($type, $name, $entry, $webDir, $output)) {
                $successful = false;
            }
        }

        $activeNames = [];
        foreach ($removedPackages as [$type, $name, $entry]) {
            try {
                if (!$this->planRemovedPackage($type, $name, $entry, $webDir, $force, $confirmOverwrite, $operations, $output, $activeNames)) {
                    $successful = false;
                }
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>Removed %s %s: %s</error>', $type->value, $name, $exception->getMessage()));
                $successful = false;
            }
        }

        if ($operations !== []) {
            $enableMaintenance = $previousCoreVersion !== null;
            try {
                $this->maintenanceMode->run($webDir, $enableMaintenance, function () use ($operations, $output): void {
                    foreach ($operations as [$message, $operation]) {
                        $operation();
                        $output->writeln($message);
                    }
                });
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));
                $successful = false;
            }
        }

        if ($coreVersion !== null && $previousCoreVersion !== null && $previousCoreVersion !== $coreVersion) {
            $output->writeln('WordPress core files changed. Run `wpm wp core update-db` or visit wp-admin to check for a database update.');
        }

        if ($successful) {
            $output->writeln($operations === [] ? 'Everything is up to date.' : 'All packages installed successfully.');
        } else {
            $output->writeln('One or more packages could not be installed.');
        }

        return $successful;
    }

    private function planCore(array $entry, ?string $webVersion, string $webDir, array &$operations, OutputInterface $output): string
    {
        $lockedVersion = $entry['version'] ?? null;
        if (!is_string($lockedVersion)) {
            throw new \RuntimeException('The lock entry has no version.');
        }

        $vendorRoot = rtrim($this->composer->vendorDir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, CoreInstaller::PACKAGE);
        if (!is_dir($vendorRoot)) {
            throw new \RuntimeException(sprintf('Composer did not install %s in the configured vendor directory.', CoreInstaller::PACKAGE));
        }

        $vendorVersion = $this->wordpressDetector->detectVersion($vendorRoot);
        if ($vendorVersion !== $lockedVersion) {
            throw new \RuntimeException(sprintf(
                'Composer installed version %s, but wpackage-lock.json expects %s. Check that composer.lock and wpackage-lock.json were committed together.',
                $vendorVersion ?? 'unknown',
                $lockedVersion
            ));
        }

        if ($webVersion === $lockedVersion) {
            $output->writeln(sprintf('WordPress core is up to date (%s).', $lockedVersion), OutputInterface::VERBOSITY_VERBOSE);

            return $lockedVersion;
        }

        $operations[] = [
            sprintf('Installed WordPress core %s.', $lockedVersion),
            fn () => $this->coreInstaller->copyCore($vendorRoot, $webDir),
        ];

        return $lockedVersion;
    }

    private function planComposerPackage(
        PackageType $type,
        string $name,
        array $entry,
        string $webDir,
        bool $force,
        callable $confirmOverwrite,
        array &$operations,
        OutputInterface $output
    ): void {
        $lockedVersion = $entry['version'] ?? null;
        if (!is_string($lockedVersion)) {
            throw new \RuntimeException('The lock entry has no version.');
        }

        $vendorRoot = rtrim($this->composer->vendorDir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . $type->composerNamespace() . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($vendorRoot)) {
            throw new \RuntimeException(sprintf(
                'Composer did not install %s/%s at the configured vendor path.',
                $type->composerNamespace(),
                $name
            ));
        }

        $vendorVersion = $this->versionReader->read($type, $vendorRoot);
        if ($vendorVersion !== $lockedVersion) {
            throw new \RuntimeException(sprintf(
                'Composer installed version %s, but wpackage-lock.json expects %s. Check that composer.lock and wpackage-lock.json were committed together.',
                $vendorVersion ?? 'unknown',
                $lockedVersion
            ));
        }

        $targetDir = $this->targetDir($webDir, $type, $name);
        if (is_link($targetDir)) {
            throw new \RuntimeException(sprintf('%s is a symbolic link; refusing to replace it.', $targetDir));
        }
        if (file_exists($targetDir) && !is_dir($targetDir)) {
            throw new \RuntimeException(sprintf('%s exists but is not a directory.', $targetDir));
        }

        if (is_dir($targetDir)) {
            $webVersion = $this->versionReader->read($type, $targetDir);
            if ($webVersion === $lockedVersion) {
                $baseline = $entry['hash'] ?? null;
                if (is_string($baseline) && $baseline === $this->fileChecksums->hash($targetDir)) {
                    $output->writeln(sprintf('%s %s is up to date (%s).', ucfirst($type->value), $name, $lockedVersion), OutputInterface::VERBOSITY_VERBOSE);

                    return;
                }

                $output->writeln(sprintf(
                    '<comment>%s: files in %s differ from installed version %s.</comment>',
                    $name,
                    $targetDir,
                    $lockedVersion
                ));
                if (!is_string($baseline)) {
                    $output->writeln('  The lock entry has no hash; the package cannot be verified.');
                }
                $output->writeln('Replacing this directory will synchronize it with the package and delete additional files.');
                if (!$force && !$confirmOverwrite(sprintf('Overwrite %s?', $name))) {
                    throw new \RuntimeException('Overwrite declined; the directory was left unchanged.');
                }
            }
        }

        $operations[] = [
            sprintf('Installed %s %s (%s).', $type->value, $name, $lockedVersion),
            function () use ($vendorRoot, $targetDir): void {
                $this->filesystem->mirror($vendorRoot, $targetDir, null, ['override' => true, 'delete' => true]);
                $path = $targetDir . DIRECTORY_SEPARATOR . '.gitignore';
                if (file_put_contents($path, "*\n", LOCK_EX) !== 2) {
                    throw new \RuntimeException(sprintf('Could not write %s.', $path));
                }
            },
        ];
    }

    private function checkFilesPackage(PackageType $type, string $name, array $entry, string $webDir, OutputInterface $output): bool
    {
        $targetDir = $this->targetDir($webDir, $type, $name);
        if (!is_dir($targetDir) || is_link($targetDir)) {
            $output->writeln(sprintf(
                '<error>%s %s is managed as local files, but %s is missing. Restore it from Git; wpm cannot recreate it.</error>',
                ucfirst($type->value),
                $name,
                $targetDir
            ));

            return false;
        }

        $baseline = $entry['hash'] ?? null;
        if (!is_string($baseline)) {
            $output->writeln(sprintf('<comment>%s: the lock entry has no hash; local files cannot be checked.</comment>', $name));

            return true;
        }

        if ($baseline !== $this->fileChecksums->hash($targetDir)) {
            $output->writeln(sprintf('<comment>%s: file-managed package differs from wpackage-lock.json (files changed locally).</comment>', $name));
        } else {
            $output->writeln(sprintf('%s %s is managed as local files and matches the lock file.', ucfirst($type->value), $name));
        }

        return true;
    }

    private function planRemovedPackage(
        PackageType $type,
        string $name,
        array $entry,
        string $webDir,
        bool $force,
        callable $confirmOverwrite,
        array &$operations,
        OutputInterface $output,
        array &$activeNames
    ): bool {
        if (!$this->isValidName($name)) {
            $output->writeln(sprintf('<error>"%s" is not a valid %s directory name.</error>', $name, $type->value));

            return false;
        }

        $targetDir = $this->targetDir($webDir, $type, $name);
        if (!file_exists($targetDir) && !is_link($targetDir)) {
            return true;
        }
        if (is_link($targetDir)) {
            $output->writeln(sprintf('<error>Removed %s %s: %s is a symbolic link; refusing to remove it.</error>', $type->value, $name, $targetDir));

            return false;
        }
        if (!is_dir($targetDir)) {
            $output->writeln(sprintf('<error>Removed %s %s: %s exists but is not a directory.</error>', $type->value, $name, $targetDir));

            return false;
        }

        $baseline = $entry['hash'] ?? null;
        if (!is_string($baseline) || $baseline !== $this->fileChecksums->hash($targetDir)) {
            $output->writeln(sprintf('<comment>%s: removed package files in %s differ from the lock-file hash or cannot be verified.</comment>', $name, $targetDir));
            if (!$force && !$confirmOverwrite(sprintf('Remove changed files for %s?', $name))) {
                $output->writeln(sprintf('<comment>Removed %s %s was left unchanged.</comment>', $type->value, $name));

                return false;
            }
        }

        $section = $type->manifestSection();
        if (!array_key_exists($section, $activeNames)) {
            $activeNames[$section] = $this->activePackageChecker->activeNames($type);
            if ($activeNames[$section] === null) {
                $output->writeln(sprintf('<comment>Could not check whether removed %s %s is active; wp-cli or the WordPress database is unavailable.</comment>', $type->value, $name));
            }
        }
        $active = $activeNames[$section];
        if ($active !== null && in_array($name, $active, true)) {
            if ($type === PackageType::Theme && !$force) {
                $output->writeln(sprintf('<error>Removed theme %s is active or is the active theme parent. Switch themes first, or use --force.</error>', $name));

                return false;
            }
            if ($type === PackageType::Plugin && !$force && !$confirmOverwrite(sprintf('Remove active plugin %s?', $name))) {
                $output->writeln(sprintf('<comment>Removed plugin %s is active and was left unchanged.</comment>', $name));

                return false;
            }
            if ($type === PackageType::Plugin) {
                $output->writeln(sprintf('<comment>Removed plugin %s is active; removing its files does not deactivate it.</comment>', $name));
            }
        }

        $operations[] = [
            sprintf('Removed %s %s.', $type->value, $name),
            fn () => $this->filesystem->remove($targetDir),
        ];

        return true;
    }

    private function targetDir(string $webDir, PackageType $type, string $name): string
    {
        return $webDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR
            . $type->contentDirectory() . DIRECTORY_SEPARATOR . $name;
    }

    private function isValidName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) === 1 && !str_contains($name, '..');
    }
}
