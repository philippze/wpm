<?php

declare(strict_types=1);

namespace Wpm\Service;

use Composer\Semver\VersionParser;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Environment\PackageVersionReader;
use Wpm\Infrastructure\Composer;
use Wpm\Infrastructure\ComposerUnavailableException;
use Wpm\Infrastructure\FileChecksums;
use Wpm\Lock\LockFile;
use Wpm\Manifest\Manifest;
use Wpm\Manifest\ManifestFile;
use Wpm\Package\PackageType;

final class PackageInstaller
{
    private const WP_PACKAGES_REPOSITORY = 'https://repo.wp-packages.org';

    public const ADOPTED = 'adopted';
    public const UNAVAILABLE = 'unavailable';
    public const FAILED = 'failed';

    private readonly ManifestFile $manifestFile;
    private readonly LockFile $lockFile;
    private readonly Composer $composer;
    private readonly Filesystem $filesystem;
    private readonly FileChecksums $fileChecksums;
    private readonly PackageVersionReader $versionReader;
    private readonly MaintenanceMode $maintenanceMode;

    public function __construct(private readonly string $projectDir)
    {
        $this->manifestFile = new ManifestFile($projectDir);
        $this->lockFile = new LockFile($projectDir);
        $this->composer = new Composer($projectDir);
        $this->filesystem = new Filesystem();
        $this->fileChecksums = new FileChecksums();
        $this->versionReader = new PackageVersionReader();
        $this->maintenanceMode = new MaintenanceMode($this->filesystem);
    }

    public function install(
        PackageType $type,
        array $specifications,
        bool $force,
        callable $confirmOverwrite,
        OutputInterface $output
    ): bool {
        if (!$this->manifestFile->exists()) {
            $output->writeln('<error>wpackage.json does not exist. Run wpm init first.</error>');

            return false;
        }

        if ($specifications === []) {
            $output->writeln('<error>Specify at least one package name.</error>');

            return false;
        }

        try {
            $manifest = $this->manifestFile->read();
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }
        $parsedSpecifications = [];
        $successful = true;
        foreach ($specifications as $specification) {
            try {
                $parsedSpecifications[] = $this->parseSpecification($specification);
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));
                $successful = false;
            }
        }

        if ($parsedSpecifications === []) {
            return false;
        }

        $lock = $this->lockFile->read();
        $composerSpecifications = [];
        foreach ($parsedSpecifications as [$name, $requestedConstraint]) {
            $lockEntry = $lock[$type->manifestSection()][$name] ?? null;
            if (LockFile::isFilesSource($lockEntry)) {
                $output->writeln(sprintf(
                    '<error>%s is managed as local files. Use wpm install %s <file.zip> to update it.</error>',
                    $name,
                    $type->value
                ));
                $successful = false;
                continue;
            }

            $composerSpecifications[] = [$name, $requestedConstraint];
        }
        $parsedSpecifications = $composerSpecifications;
        if ($parsedSpecifications === []) {
            return false;
        }

        try {
            $this->configureComposer($output);
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }

        foreach ($parsedSpecifications as [$name, $requestedConstraint]) {
            try {
                $manifest = $this->installOne(
                    $type,
                    $name,
                    $requestedConstraint,
                    $manifest,
                    $force,
                    $confirmOverwrite,
                    $output
                );
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s: %s</error>', $name, $exception->getMessage()));
                $successful = false;
            }
        }

        if ($successful) {
            $output->writeln(sprintf('All %s packages installed successfully.', $type->value));
        } else {
            $output->writeln(sprintf('One or more %s packages could not be installed.', $type->value));
        }

        return $successful;
    }

    public function adoptExisting(
        PackageType $type,
        string $name,
        bool $force,
        callable $confirmOverwrite,
        OutputInterface $output
    ): string {
        if (!$this->manifestFile->exists()) {
            $output->writeln('<error>wpackage.json does not exist. Run wpm init first.</error>');

            return self::FAILED;
        }

        try {
            $manifest = $this->manifestFile->read();
            $this->configureComposer($output);
            $this->installOne($type, $name, null, $manifest, $force, $confirmOverwrite, $output);

            return self::ADOPTED;
        } catch (PackageUnavailableException $exception) {
            $output->writeln(sprintf('<comment>%s is not available through Composer; registering its existing files instead.</comment>', $name));

            return self::UNAVAILABLE;
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s: %s</error>', $name, $exception->getMessage()));

            return self::FAILED;
        }
    }

    public function update(
        PackageType $type,
        array $names,
        bool $force,
        callable $confirmOverwrite,
        OutputInterface $output,
        bool $skipZipPackages = false
    ): bool {
        if (!$this->manifestFile->exists()) {
            $output->writeln('<error>wpackage.json does not exist. Run wpm init first.</error>');

            return false;
        }

        try {
            $manifest = $this->manifestFile->read();
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }

        $section = $type->manifestSection();
        $manifestPackages = $manifest->{$section};
        if ($names === []) {
            $names = array_keys($manifestPackages);
        }
        if ($names === []) {
            $output->writeln(sprintf('No %s packages are managed by wpm.', $type->value));

            return true;
        }

        $successful = true;
        foreach ($names as $name) {
            try {
                $this->updateOne($type, $name, $manifestPackages, $force, $confirmOverwrite, $output, $skipZipPackages);
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s: %s</error>', $name, $exception->getMessage()));
                $successful = false;
            }
        }

        if ($successful) {
            $output->writeln(sprintf('All %s packages updated successfully.', $type->value));
        } else {
            $output->writeln(sprintf('One or more %s packages could not be updated.', $type->value));
        }

        return $successful;
    }

    private function updateOne(
        PackageType $type,
        string $name,
        array $manifestPackages,
        bool $force,
        callable $confirmOverwrite,
        OutputInterface $output,
        bool $skipZipPackages
    ): void {
        $section = $type->manifestSection();
        if (!array_key_exists($name, $manifestPackages)) {
            throw new \RuntimeException(sprintf('%s is not managed by wpm.', $name));
        }

        $lock = $this->lockFile->read();
        $lockEntry = $lock[$section][$name] ?? null;
        if (LockFile::isFilesSource($lockEntry)) {
            if (!$skipZipPackages) {
                $this->reportZipPackage($type, $name, $lockEntry, $output);
            }

            return;
        }

        $this->validateName($name);
        $composerPackage = $type->composerNamespace() . '/' . $name;
        if (!is_array($lockEntry) || ($lockEntry['package'] ?? null) !== $composerPackage) {
            throw new \RuntimeException(sprintf('%s is not managed by wpm. Run wpm install %s %s first.', $name, $type->value, $name));
        }

        $constraint = $manifestPackages[$name];
        $this->validateConstraint($constraint);
        $this->configureComposer($output);
        $webDir = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web';
        $targetDir = $webDir . DIRECTORY_SEPARATOR . 'wp-content'
            . DIRECTORY_SEPARATOR . $type->contentDirectory() . DIRECTORY_SEPARATOR . $name;
        if (is_link($targetDir)) {
            throw new \RuntimeException(sprintf('%s is a symbolic link; refusing to replace it.', $targetDir));
        }
        if (file_exists($targetDir) && !is_dir($targetDir)) {
            throw new \RuntimeException(sprintf('%s exists but is not a directory.', $targetDir));
        }

        $snapshot = $this->snapshotComposerFiles();
        $completed = false;
        try {
            if ($this->composer->requiredConstraint($composerPackage) !== $constraint) {
                $this->composer->run([
                    'require',
                    $composerPackage . ':' . $constraint,
                    '--no-update',
                    '--no-interaction',
                ], $output);
            }
            $this->composer->run(['update', $composerPackage, '--no-interaction', '--no-progress'], $output);

            $vendorRoot = rtrim($this->composer->vendorDir(), DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . $type->composerNamespace() . DIRECTORY_SEPARATOR . $name;
            if (!is_dir($vendorRoot)) {
                throw new \RuntimeException(sprintf(
                    'Composer did not install %s at the configured vendor path. Check custom composer/installers paths.',
                    $composerPackage
                ));
            }

            $composerVersion = $this->composer->lockedVersion($composerPackage);
            if ($composerVersion === null) {
                throw new \RuntimeException(sprintf('Composer did not lock %s.', $composerPackage));
            }
            $version = $this->versionReader->read($type, $vendorRoot);
            if ($version === null) {
                throw new \RuntimeException(sprintf('Could not read the version from %s.', $vendorRoot));
            }

            $targetExists = is_dir($targetDir);
            if ($targetExists && ($lockEntry['version'] ?? null) === $version) {
                $completed = true;
                $output->writeln(sprintf('%s %s is already up to date (%s).', ucfirst($type->value), $name, $version), OutputInterface::VERBOSITY_VERBOSE);

                return;
            }

            $unverifiableManagedPackage = false;
            $requiresOverwrite = false;
            if ($targetExists) {
                $baseline = $lockEntry['hash'] ?? null;
                if (is_string($baseline)) {
                    $requiresOverwrite = $baseline !== $this->fileChecksums->hash($targetDir);
                } else {
                    $unverifiableManagedPackage = true;
                    $requiresOverwrite = true;
                }
            }

            if ($requiresOverwrite) {
                $installedVersion = is_string($lockEntry['version'] ?? null) ? $lockEntry['version'] : $version;
                $this->writeLocalChanges($name, $targetDir, $installedVersion, $unverifiableManagedPackage, $this->diffHint($vendorRoot, $targetDir), $output);
                if (!$force && !$confirmOverwrite(sprintf('Overwrite %s?', $name))) {
                    throw new \RuntimeException('Overwrite declined. Composer files have been restored.');
                }
            }

            $this->maintenanceMode->run($webDir, $targetExists, function () use ($vendorRoot, $targetDir): void {
                $this->filesystem->mirror($vendorRoot, $targetDir, null, ['override' => true, 'delete' => true]);
            });
            $this->writeGitIgnore($targetDir . DIRECTORY_SEPARATOR . '.gitignore');
            $this->lockFile->updatePackage($section, $name, [
                'source' => 'composer',
                'package' => $composerPackage,
                'version' => $version,
                'composerVersion' => $composerVersion,
                'hash' => $this->fileChecksums->hash($targetDir),
            ]);

            $completed = true;
            $output->writeln(sprintf('Updated %s %s (%s).', $type->value, $name, $version));
        } finally {
            if (!$completed) {
                $this->restoreComposerFiles($snapshot);
            }
        }
    }

    private function installOne(
        PackageType $type,
        string $name,
        ?string $requestedConstraint,
        Manifest $manifest,
        bool $force,
        callable $confirmOverwrite,
        OutputInterface $output
    ): Manifest {
        $this->validateName($name);
        $composerPackage = $type->composerNamespace() . '/' . $name;
        $section = $type->manifestSection();
        $manifestPackages = $manifest->{$section};
        $constraint = $requestedConstraint ?? ($manifestPackages[$name] ?? '*');
        $this->validateConstraint($constraint);

        $lockEntry = $this->lockFile->read()[$section][$name] ?? null;
        if (LockFile::isFilesSource($lockEntry)) {
            throw new \RuntimeException(sprintf(
                '%s is managed as local files. Use wpm install %s <file.zip> to update it.',
                $name,
                $type->value
            ));
        }

        $webDir = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web';
        $targetDir = $webDir . DIRECTORY_SEPARATOR . 'wp-content'
            . DIRECTORY_SEPARATOR . $type->contentDirectory() . DIRECTORY_SEPARATOR . $name;
        if (is_link($targetDir)) {
            throw new \RuntimeException(sprintf('%s is a symbolic link; refusing to replace it.', $targetDir));
        }
        if (file_exists($targetDir) && !is_dir($targetDir)) {
            throw new \RuntimeException(sprintf('%s exists but is not a directory.', $targetDir));
        }

        $lock = $this->lockFile->read();
        $lockEntry = $lock[$section][$name] ?? null;
        $managed = is_array($lockEntry);
        $targetExists = is_dir($targetDir);
        $localVersion = !$managed && $targetExists ? $this->versionReader->read($type, $targetDir) : null;
        $snapshot = $this->snapshotComposerFiles();
        $completed = false;

        try {
            try {
                $this->installComposerPackage($composerPackage, $constraint, $targetExists && !$managed ? $localVersion : null, $output);
            } catch (ComposerUnavailableException $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                if ($targetExists && !$managed) {
                    $message = $exception->getMessage() . sprintf(
                        "\nIf %s is not available via Composer but exists in web/, manage the existing files with: wpm install %s ./web/wp-content/%s/%s",
                        $name,
                        $type->value,
                        $type->contentDirectory(),
                        $name
                    );
                    if ($exception instanceof PackageUnavailableException) {
                        throw new PackageUnavailableException($message, 0, $exception);
                    }

                    throw new \RuntimeException($message, 0, $exception);
                }

                throw $exception;
            }

            $vendorRoot = rtrim($this->composer->vendorDir(), DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . $type->composerNamespace() . DIRECTORY_SEPARATOR . $name;
            if (!is_dir($vendorRoot)) {
                throw new \RuntimeException(sprintf(
                    'Composer did not install %s at the configured vendor path. Check custom composer/installers paths.',
                    $composerPackage
                ));
            }

            $composerVersion = $this->composer->lockedVersion($composerPackage);
            if ($composerVersion === null) {
                throw new \RuntimeException(sprintf('Composer did not lock %s.', $composerPackage));
            }

            $version = $this->versionReader->read($type, $vendorRoot);
            if ($version === null) {
                throw new \RuntimeException(sprintf('Could not read the version from %s.', $vendorRoot));
            }

            $sourceHash = $this->fileChecksums->hash($vendorRoot);
            $requiresOverwrite = false;
            $unverifiableManagedPackage = false;

            if ($targetExists && $managed) {
                $baseline = $lockEntry['hash'] ?? null;
                if (is_string($baseline)) {
                    $requiresOverwrite = $baseline !== $this->fileChecksums->hash($targetDir);
                } else {
                    $unverifiableManagedPackage = true;
                    $requiresOverwrite = true;
                }
            } elseif ($targetExists) {
                $requiresOverwrite = $sourceHash !== $this->fileChecksums->hash($targetDir);
            }

            if ($requiresOverwrite) {
                $this->writeLocalChanges($name, $targetDir, $version, $unverifiableManagedPackage, $this->diffHint($vendorRoot, $targetDir), $output);
                if (!$force && !$confirmOverwrite(sprintf('Overwrite %s?', $name))) {
                    throw new \RuntimeException('Overwrite declined. Composer files have been restored.');
                }
            }

            $identicalAdoption = $targetExists && !$managed && !$requiresOverwrite;
            if (!$identicalAdoption) {
                $this->maintenanceMode->run($webDir, $targetExists, function () use ($vendorRoot, $targetDir): void {
                    $this->filesystem->mirror($vendorRoot, $targetDir, null, ['override' => true, 'delete' => true]);
                });
            }

            $this->writeGitIgnore($targetDir . DIRECTORY_SEPARATOR . '.gitignore');

            $manifestPackages[$name] = $constraint;
            ksort($manifestPackages);
            $manifest = $manifest->withPackages($section, $manifestPackages);
            $this->manifestFile->save($manifest);
            $this->lockFile->updatePackage($section, $name, [
                'source' => 'composer',
                'package' => $composerPackage,
                'version' => $version,
                'composerVersion' => $composerVersion,
                'hash' => $this->fileChecksums->hash($targetDir),
            ]);

            $completed = true;
            $output->writeln(sprintf(
                '%s %s %s (%s).',
                $identicalAdoption ? 'Adopted' : 'Installed',
                $type->value,
                $name,
                $version
            ));
            if ($targetExists) {
                $output->writeln(sprintf(
                    'If these files are tracked by Git, remove them from the index with `git rm -r --cached web/wp-content/%s/%s`.',
                    $type->contentDirectory(),
                    $name
                ));
            }

            return $manifest;
        } finally {
            if (!$completed) {
                $this->restoreComposerFiles($snapshot);
            }
        }
    }

    private function reportZipPackage(PackageType $type, string $name, array $lockEntry, OutputInterface $output): void
    {
        $output->writeln(sprintf('<comment>%s is managed as local files, skipped.</comment>', $name));
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) !== 1 || str_contains($name, '..')) {
            $output->writeln('  Cannot check its files because the package directory name is invalid.');

            return;
        }

        $targetDir = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web'
            . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . $type->contentDirectory()
            . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($targetDir) || is_link($targetDir)) {
            $output->writeln('  Package files are not present in the WordPress tree; file-based updates are skipped.');

            return;
        }

        $baseline = $lockEntry['hash'] ?? null;
        if (!is_string($baseline)) {
            $output->writeln('  Local files cannot be checked because the lock entry has no hash.');

            return;
        }

        try {
            $hasLocalChanges = $baseline !== $this->fileChecksums->hash($targetDir);
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('  Could not check package files: %s', $exception->getMessage()));

            return;
        }
        if (!$hasLocalChanges) {
            $output->writeln('  Package files match the lock-file hash.');

            return;
        }

        $output->writeln(sprintf('<comment>%s: file-managed package skipped (files changed locally).</comment>', $name));
    }

    private function configureComposer(OutputInterface $output): void
    {
        $configuration = $this->composer->configuration();
        $repository = $configuration['repositories']['wp-packages'] ?? null;
        if ($repository !== ['type' => 'composer', 'url' => self::WP_PACKAGES_REPOSITORY]) {
            if ($repository !== null) {
                throw new \RuntimeException('The Composer repository named "wp-packages" is already configured differently.');
            }
            $this->composer->run([
                'config',
                'repositories.wp-packages',
                'composer',
                self::WP_PACKAGES_REPOSITORY,
            ], $output);
        }

        $configuration = $this->composer->configuration();
        if (($configuration['config']['allow-plugins']['composer/installers'] ?? null) !== true) {
            $this->composer->run([
                'config',
                '--json',
                'allow-plugins.composer/installers',
                'true',
            ], $output);
        }

        $configuration = $this->composer->configuration();
        $existingPaths = $configuration['extra']['installer-paths'] ?? [];
        if (!is_array($existingPaths)) {
            throw new \RuntimeException('The Composer extra.installer-paths configuration must be an object.');
        }

        $vendorDir = $this->composer->configuredVendorDir();
        if (str_starts_with($vendorDir, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $vendorDir) === 1) {
            throw new \RuntimeException('WP Packages must be installed under a project-relative Composer vendor-dir.');
        }
        $vendorDir = trim($vendorDir, '/\\');
        $paths = [
            $vendorDir . '/wp-plugin/{$name}/' => ['type:wordpress-plugin'],
            $vendorDir . '/wp-theme/{$name}/' => ['type:wordpress-theme'],
        ];
        foreach ($existingPaths as $path => $filters) {
            if (array_key_exists($path, $paths)) {
                $paths[$path] = array_values(array_unique(array_merge($paths[$path], (array) $filters)));
            } else {
                $paths[$path] = $filters;
            }
        }

        if (($configuration['extra']['installer-paths'] ?? null) !== $paths) {
            $this->composer->run([
                'config',
                '--json',
                'extra.installer-paths',
                json_encode($paths, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ], $output);
        }
    }

    private function installComposerPackage(
        string $package,
        string $constraint,
        ?string $adoptVersion,
        OutputInterface $output
    ): void {
        if ($adoptVersion !== null) {
            try {
                $this->composer->run([
                    'require',
                    $package . ':' . $constraint,
                    '--no-update',
                    '--no-interaction',
                ], $output);
                $this->composer->run([
                    'update',
                    $package,
                    '--with',
                    $package . ':' . $adoptVersion,
                    '--no-interaction',
                    '--no-progress',
                ], $output);

                return;
            } catch (ComposerUnavailableException $exception) {
                throw $exception;
            } catch (\Throwable) {
                try {
                    $this->requirePackage($package, $constraint, $output);
                } catch (\Throwable $exception) {
                    throw $this->packageUnavailable($package, $exception);
                }

                return;
            }
        }

        try {
            if ($this->composer->requiredConstraint($package) === $constraint) {
                $this->composer->run(['install', '--no-interaction', '--no-progress'], $output);
            } else {
                $this->requirePackage($package, $constraint, $output);
            }
        } catch (\Throwable $exception) {
            if ($exception instanceof ComposerUnavailableException) {
                throw $exception;
            }

            throw $this->packageUnavailable($package, $exception);
        }
    }

    private function requirePackage(string $package, string $constraint, OutputInterface $output): void
    {
        $this->composer->run([
            'require',
            $package . ':' . $constraint,
            '--no-interaction',
            '--no-progress',
        ], $output);
    }

    private function packageUnavailable(
        string $package,
        \Throwable $exception
    ): PackageUnavailableException|ComposerUnavailableException
    {
        if ($exception instanceof ComposerUnavailableException) {
            return $exception;
        }

        return new PackageUnavailableException(sprintf(
            'Could not install %s from WP Packages. For premium or custom packages, install them by another method and add them to wpm later.',
            $package
        ), 0, $exception);
    }

    private function parseSpecification(string $specification): array
    {
        if (substr_count($specification, '@') > 1) {
            throw new \InvalidArgumentException(sprintf('Invalid package specification "%s".', $specification));
        }

        [$name, $constraint] = array_pad(explode('@', $specification, 2), 2, null);
        $this->validateName($name);
        if ($constraint === '') {
            throw new \InvalidArgumentException(sprintf('A version constraint is missing in "%s".', $specification));
        }
        if ($constraint !== null) {
            $this->validateConstraint($constraint);
        }

        return [$name, $constraint];
    }

    private function validateName(string $name): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9._-]*$/', $name) !== 1 || str_contains($name, '..')) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid plugin or theme directory name.', $name));
        }
    }

    private function validateConstraint(string $constraint): void
    {
        try {
            (new VersionParser())->parseConstraints($constraint);
        } catch (\UnexpectedValueException $exception) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid version constraint.', $constraint), 0, $exception);
        }
    }

    private function writeLocalChanges(
        string $name,
        string $targetDir,
        string $version,
        bool $unverifiable,
        ?string $diffHint,
        OutputInterface $output
    ): void
    {
        $output->writeln(sprintf('<comment>%s: files in %s differ from installed version %s.</comment>', $name, $targetDir, $version));
        if ($unverifiable) {
            $output->writeln('  The existing lock entry has no hash; the package cannot be verified.');
        }
        if ($diffHint !== null) {
            $output->writeln('  Compare with the Composer source using: ' . $diffHint);
        }
        $output->writeln('Replacing this directory will synchronize it with the package and delete additional files.');
    }

    private function diffHint(string $sourceDir, string $targetDir): string
    {
        $projectRoot = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $sourcePath = str_starts_with($sourceDir, $projectRoot) ? substr($sourceDir, strlen($projectRoot)) : $sourceDir;
        $targetPath = str_starts_with($targetDir, $projectRoot) ? substr($targetDir, strlen($projectRoot)) : $targetDir;

        return sprintf('diff -r %s %s', escapeshellarg($sourcePath), escapeshellarg($targetPath));
    }

    private function writeGitIgnore(string $path): void
    {
        if (file_put_contents($path, "*\n", LOCK_EX) !== 2) {
            throw new \RuntimeException(sprintf('Could not write %s.', $path));
        }
    }

    private function snapshotComposerFiles(): array
    {
        $snapshot = [];
        foreach (['composer.json', 'composer.lock'] as $filename) {
            $path = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
            $snapshot[$path] = is_file($path) ? file_get_contents($path) : null;
        }

        return $snapshot;
    }

    private function restoreComposerFiles(array $snapshot): void
    {
        foreach ($snapshot as $path => $contents) {
            if ($contents === null) {
                if (is_file($path)) {
                    @unlink($path);
                }
            } elseif (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
                throw new \RuntimeException(sprintf('Could not restore %s.', $path));
            }
        }
    }
}