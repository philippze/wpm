<?php

declare(strict_types=1);

namespace Wpm\Service;

use Composer\Semver\VersionParser;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Environment\PackageVersionReader;
use Wpm\Infrastructure\Composer;
use Wpm\Infrastructure\FileChecksums;
use Wpm\Lock\LockFile;
use Wpm\Manifest\Manifest;
use Wpm\Manifest\ManifestFile;
use Wpm\Package\PackageType;

final class PackageInstaller
{
    private const WP_PACKAGES_REPOSITORY = 'https://repo.wp-packages.org';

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
            if (is_array($lockEntry) && ($lockEntry['source'] ?? null) === 'zip') {
                $output->writeln(sprintf(
                    '<error>%s is managed from a ZIP file. Use wpm install %s <file.zip> to update it.</error>',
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

    public function update(
        PackageType $type,
        array $names,
        bool $force,
        callable $confirmOverwrite,
        OutputInterface $output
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
                $this->updateOne($type, $name, $manifestPackages, $force, $confirmOverwrite, $output);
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
        OutputInterface $output
    ): void {
        $section = $type->manifestSection();
        if (!array_key_exists($name, $manifestPackages)) {
            throw new \RuntimeException(sprintf('%s is not managed by wpm.', $name));
        }

        $lock = $this->lockFile->read();
        $lockEntry = $lock[$section][$name] ?? null;
        if (is_array($lockEntry) && ($lockEntry['source'] ?? null) === 'zip') {
            $this->reportZipPackage($type, $name, $lockEntry, $output);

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
                $output->writeln(sprintf('%s %s is already up to date (%s).', ucfirst($type->value), $name, $version));

                return;
            }

            $differences = ['modified' => [], 'missing' => [], 'added' => []];
            $unverifiableManagedPackage = false;
            $requiresOverwrite = false;
            if ($targetExists) {
                $baseline = $lockEntry['checksums'] ?? null;
                if (is_array($baseline)) {
                    $differences = $this->fileChecksums->differences($baseline, $this->fileChecksums->collect($targetDir));
                    $requiresOverwrite = $differences['modified'] !== [] || $differences['missing'] !== [] || $differences['added'] !== [];
                } else {
                    $unverifiableManagedPackage = true;
                    $requiresOverwrite = true;
                }
            }

            if ($requiresOverwrite) {
                $this->writeDifferences($name, $differences, $unverifiableManagedPackage, $output);
                if (!$force && !$confirmOverwrite(sprintf('Overwrite %s?', $name))) {
                    throw new \RuntimeException('Overwrite declined. Composer files have been restored.');
                }
            }

            $this->maintenanceMode->run($webDir, $targetExists, function () use ($vendorRoot, $targetDir): void {
                $this->filesystem->mirror($vendorRoot, $targetDir, null, ['override' => true, 'delete' => true]);
            });
            $this->writeGitIgnore($targetDir . DIRECTORY_SEPARATOR . '.gitignore');
            $checksums = $this->fileChecksums->collect($targetDir);
            $this->lockFile->updatePackage($section, $name, [
                'source' => 'composer',
                'package' => $composerPackage,
                'version' => $version,
                'composerVersion' => $composerVersion,
                'checksums' => $checksums,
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
        if (is_array($lockEntry) && ($lockEntry['source'] ?? null) === 'zip') {
            throw new \RuntimeException(sprintf(
                '%s is managed from a ZIP file. Use wpm install %s <file.zip> to update it.',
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
            $this->installComposerPackage($composerPackage, $constraint, $targetExists && !$managed ? $localVersion : null, $output);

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

            $sourceChecksums = $this->fileChecksums->collect($vendorRoot);
            $requiresOverwrite = false;
            $differences = ['modified' => [], 'missing' => [], 'added' => []];
            $unverifiableManagedPackage = false;

            if ($targetExists && $managed) {
                $baseline = $lockEntry['checksums'] ?? null;
                if (is_array($baseline)) {
                    $differences = $this->fileChecksums->differences($baseline, $this->fileChecksums->collect($targetDir));
                    $requiresOverwrite = $differences['modified'] !== [] || $differences['missing'] !== [] || $differences['added'] !== [];
                } else {
                    $unverifiableManagedPackage = true;
                    $requiresOverwrite = true;
                }
            } elseif ($targetExists) {
                $differences = $this->fileChecksums->differences($sourceChecksums, $this->fileChecksums->collect($targetDir));
                $requiresOverwrite = $differences['modified'] !== [] || $differences['missing'] !== [] || $differences['added'] !== [];
            }

            if ($requiresOverwrite) {
                $this->writeDifferences($name, $differences, $unverifiableManagedPackage, $output);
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
            $checksums = $this->fileChecksums->collect($targetDir);

            $manifestPackages[$name] = $constraint;
            ksort($manifestPackages);
            $manifest = $section === 'plugins'
                ? new Manifest($manifest->core, $manifestPackages, $manifest->themes)
                : new Manifest($manifest->core, $manifest->plugins, $manifestPackages);
            $this->manifestFile->save($manifest);
            $this->lockFile->updatePackage($section, $name, [
                'source' => 'composer',
                'package' => $composerPackage,
                'version' => $version,
                'composerVersion' => $composerVersion,
                'checksums' => $checksums,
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
        $output->writeln(sprintf('<comment>%s is installed from a ZIP file, skipped.</comment>', $name));
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) !== 1 || str_contains($name, '..')) {
            $output->writeln('  Cannot check its files because the package directory name is invalid.');

            return;
        }

        $targetDir = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web'
            . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . $type->contentDirectory()
            . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($targetDir) || is_link($targetDir)) {
            $output->writeln('  Package files are not present in the WordPress tree; ZIP updates are skipped.');

            return;
        }

        $baseline = $lockEntry['checksums'] ?? null;
        if (!is_array($baseline)) {
            $output->writeln('  Local files cannot be checked because the lock entry has no checksums.');

            return;
        }

        try {
            $differences = $this->fileChecksums->differences($baseline, $this->fileChecksums->collect($targetDir));
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('  Could not check ZIP package files: %s', $exception->getMessage()));

            return;
        }
        if ($differences['modified'] === [] && $differences['missing'] === [] && $differences['added'] === []) {
            $output->writeln('  ZIP package files match the lock-file checksums.');

            return;
        }

        $output->writeln(sprintf('<comment>%s has local file changes:</comment>', $name));
        foreach (['modified' => 'Modified', 'missing' => 'Missing', 'added' => 'Additional'] as $differenceType => $label) {
            foreach ($differences[$differenceType] as $path) {
                $output->writeln(sprintf('  %s: %s', $label, $path));
            }
        }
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

    private function packageUnavailable(string $package, \Throwable $exception): \RuntimeException
    {
        return new \RuntimeException(sprintf(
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

    private function writeDifferences(string $name, array $differences, bool $unverifiable, OutputInterface $output): void
    {
        $output->writeln(sprintf('<comment>%s already exists with local changes:</comment>', $name));
        if ($unverifiable) {
            $output->writeln('  Existing lock data has no file checksums; the package cannot be verified.');
        }

        foreach (['modified' => 'Modified', 'missing' => 'Missing', 'added' => 'Additional'] as $type => $label) {
            foreach ($differences[$type] as $path) {
                $output->writeln(sprintf('  %s: %s', $label, $path));
            }
        }
        $output->writeln('Replacing this directory will synchronize it with the package and delete additional files.');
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