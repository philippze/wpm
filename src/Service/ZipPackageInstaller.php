<?php

declare(strict_types=1);

namespace Wpm\Service;

use Composer\Semver\Comparator;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Environment\PackageVersionReader;
use Wpm\Infrastructure\FileChecksums;
use Wpm\Infrastructure\ZipExtractor;
use Wpm\Lock\LockFile;
use Wpm\Manifest\Manifest;
use Wpm\Manifest\ManifestFile;
use Wpm\Package\PackageType;

final class ZipPackageInstaller
{
    private readonly ManifestFile $manifestFile;
    private readonly LockFile $lockFile;
    private readonly Filesystem $filesystem;
    private readonly ZipExtractor $zipExtractor;
    private readonly PackageVersionReader $versionReader;
    private readonly FileChecksums $fileChecksums;
    private readonly MaintenanceMode $maintenanceMode;

    public function __construct(private readonly string $projectDir)
    {
        $this->manifestFile = new ManifestFile($projectDir);
        $this->lockFile = new LockFile($projectDir);
        $this->filesystem = new Filesystem();
        $this->zipExtractor = new ZipExtractor();
        $this->versionReader = new PackageVersionReader();
        $this->fileChecksums = new FileChecksums();
        $this->maintenanceMode = new MaintenanceMode($this->filesystem);
    }

    public function install(
        PackageType $type,
        array $archives,
        ?string $expectedName,
        bool $force,
        callable $confirm,
        OutputInterface $output
    ): bool {
        if (!$this->manifestFile->exists()) {
            $output->writeln('<error>wpackage.json does not exist. Run wpm init first.</error>');

            return false;
        }

        if ($archives === []) {
            $output->writeln('<error>Specify at least one ZIP archive.</error>');

            return false;
        }

        try {
            $manifest = $this->manifestFile->read();
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }

        $successful = true;
        foreach ($archives as $archive) {
            try {
                $manifest = $this->installOne($type, $archive, $expectedName, $manifest, $force, $confirm, $output);
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s: %s</error>', basename($archive), $exception->getMessage()));
                $successful = false;
            }
        }

        if ($successful) {
            $output->writeln(sprintf('All %s ZIP packages installed successfully.', $type->value));
        } else {
            $output->writeln(sprintf('One or more %s ZIP packages could not be installed.', $type->value));
        }

        return $successful;
    }

    public function installDetectingType(
        array $archives,
        ?string $expectedName,
        bool $force,
        callable $confirm,
        OutputInterface $output
    ): bool {
        $successful = true;
        $archivesByType = [];
        foreach ($archives as $archive) {
            try {
                $archivesByType[$this->detectType($archive)->value][] = $archive;
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s: %s</error>', basename($archive), $exception->getMessage()));
                $successful = false;
            }
        }

        foreach ($archivesByType as $type => $typeArchives) {
            if (!$this->install(PackageType::from($type), $typeArchives, $expectedName, $force, $confirm, $output)) {
                $successful = false;
            }
        }

        return $successful;
    }

    public function detectType(string $archivePath): PackageType
    {
        $extracted = $this->zipExtractor->extract($archivePath);
        try {
            $isPlugin = $this->versionReader->read(PackageType::Plugin, $extracted['packageDirectory']) !== null;
            $isTheme = $this->versionReader->read(PackageType::Theme, $extracted['packageDirectory']) !== null;
        } finally {
            $this->filesystem->remove($extracted['temporaryDirectory']);
        }

        if ($isPlugin && !$isTheme) {
            return PackageType::Plugin;
        }
        if ($isTheme && !$isPlugin) {
            return PackageType::Theme;
        }
        if ($isPlugin && $isTheme) {
            throw new \RuntimeException('The ZIP package looks like both a plugin and a theme. Specify the type: wpm install plugin|theme <file>.zip');
        }

        throw new \RuntimeException('The ZIP package contains neither a plugin header with a version nor a theme style.css with a version.');
    }

    private function installOne(
        PackageType $type,
        string $archivePath,
        ?string $expectedName,
        Manifest $manifest,
        bool $force,
        callable $confirm,
        OutputInterface $output
    ): Manifest {
        $extracted = $this->zipExtractor->extract($archivePath);
        try {
            $name = $extracted['packageName'];
            $this->validateName($name);
            if ($expectedName !== null && $expectedName !== $name) {
                throw new \RuntimeException(sprintf(
                    'The supplied package name "%s" does not match the ZIP directory name "%s".',
                    $expectedName,
                    $name
                ));
            }

            $version = $this->versionReader->read($type, $extracted['packageDirectory']);
            if ($version === null) {
                throw new \RuntimeException(sprintf('Could not read a valid %s name and version from the ZIP package.', $type->value));
            }

            $section = $type->manifestSection();
            $manifestPackages = $manifest->{$section};
            $constraint = $manifestPackages[$name] ?? '*';
            $this->validateConstraint($constraint);

            $lock = $this->lockFile->read();
            $lockEntry = $lock[$section][$name] ?? null;
            if (is_array($lockEntry) && ($lockEntry['source'] ?? null) !== 'zip') {
                throw new \RuntimeException(sprintf(
                    '%s is already managed by another source. Switching between Composer and ZIP sources is not supported.',
                    $name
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

            $targetExists = is_dir($targetDir);
            $sourceHash = $this->fileChecksums->hash($extracted['packageDirectory']);
            $unverifiable = false;
            $warnings = [];
            if ($targetExists && is_array($lockEntry)) {
                $baseline = $lockEntry['hash'] ?? null;
                if (is_string($baseline)) {
                    $hasLocalChanges = $baseline !== $this->fileChecksums->hash($targetDir);
                } else {
                    $unverifiable = true;
                    $hasLocalChanges = false;
                }
            } elseif ($targetExists) {
                $hasLocalChanges = $sourceHash !== $this->fileChecksums->hash($targetDir);
            } else {
                $hasLocalChanges = false;
            }
            $hasDifferences = $unverifiable || $hasLocalChanges;

            try {
                if (!Semver::satisfies($version, $constraint)) {
                    $warnings[] = sprintf('Version %s of %s does not satisfy the manifest constraint "%s".', $version, $name, $constraint);
                }
            } catch (\Throwable) {
                $warnings[] = sprintf('Could not compare ZIP version %s with manifest constraint "%s".', $version, $constraint);
            }
            $previousVersion = is_array($lockEntry) && is_string($lockEntry['version'] ?? null)
                ? $lockEntry['version']
                : null;
            if ($previousVersion !== null) {
                try {
                    if (Comparator::lessThan($version, $previousVersion)) {
                        $warnings[] = sprintf('%s %s is older than the installed version %s.', $name, $version, $previousVersion);
                    }
                } catch (\Throwable) {
                    $warnings[] = sprintf('Could not compare ZIP version %s with installed version %s.', $version, $previousVersion);
                }
            }

            foreach ($warnings as $warning) {
                $output->writeln('<comment>Warning: ' . $warning . '</comment>');
            }
            if ($hasDifferences) {
                $this->writeLocalChanges($name, $targetDir, $previousVersion ?? $version, $unverifiable, $output);
            }

            if (($warnings !== [] || $hasDifferences) && !$force && !$confirm(sprintf('Continue with ZIP package %s?', $name))) {
                throw new \RuntimeException('Installation declined; existing files were left unchanged.');
            }

            $adoptedIdenticalPackage = $targetExists
                && !$hasDifferences
                && $warnings === []
                && (!is_array($lockEntry) || $previousVersion === $version);
            if (!$adoptedIdenticalPackage) {
                $this->maintenanceMode->run($webDir, $targetExists, function () use ($extracted, $targetDir): void {
                    $this->filesystem->mirror($extracted['packageDirectory'], $targetDir, null, ['override' => true, 'delete' => true]);
                });
            }

            $manifestPackages[$name] = $constraint;
            ksort($manifestPackages);
            $manifest = $section === 'plugins'
                ? new Manifest($manifest->core, $manifestPackages, $manifest->themes)
                : new Manifest($manifest->core, $manifest->plugins, $manifestPackages);
            $this->manifestFile->save($manifest);
            $this->lockFile->updatePackage($section, $name, [
                'source' => 'zip',
                'version' => $version,
                'hash' => $this->fileChecksums->hash($targetDir),
            ]);

            $output->writeln(sprintf('%s %s %s (%s).', $adoptedIdenticalPackage ? 'Adopted' : 'Installed', $type->value, $name, $version));
            $output->writeln(sprintf('Commit web/wp-content/%s/%s to Git; wpm does not ignore ZIP-installed files.', $type->contentDirectory(), $name));

            return $manifest;
        } finally {
            $this->filesystem->remove($extracted['temporaryDirectory']);
        }
    }

    private function validateName(string $name): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) !== 1 || str_contains($name, '..')) {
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

    private function writeLocalChanges(string $name, string $targetDir, string $version, bool $unverifiable, OutputInterface $output): void
    {
        $output->writeln(sprintf('<comment>%s: files in %s differ from version %s.</comment>', $name, $targetDir, $version));
        if ($unverifiable) {
            $output->writeln('  The existing lock entry has no hash; the package cannot be verified.');
        }
        $output->writeln('Replacing this directory will synchronize it with the ZIP package and delete additional files.');
    }
}