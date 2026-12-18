<?php

declare(strict_types=1);

namespace Wpm\Service;

use Symfony\Component\Console\Output\OutputInterface;
use Wpm\Environment\PackageVersionReader;
use Wpm\Infrastructure\Composer;
use Wpm\Infrastructure\FileChecksums;
use Wpm\Lock\LockFile;
use Wpm\Manifest\Manifest;
use Wpm\Manifest\ManifestFile;
use Wpm\Package\PackageType;

final class PackageImporter
{
    private readonly ManifestFile $manifestFile;
    private readonly LockFile $lockFile;
    private readonly Composer $composer;
    private readonly PackageVersionReader $versionReader;
    private readonly FileChecksums $fileChecksums;

    public function __construct(private readonly string $projectDir)
    {
        $this->manifestFile = new ManifestFile($projectDir);
        $this->lockFile = new LockFile($projectDir);
        $this->composer = new Composer($projectDir);
        $this->versionReader = new PackageVersionReader();
        $this->fileChecksums = new FileChecksums();
    }

    public function discoverUnmanaged(?PackageType $type, OutputInterface $output): array
    {
        if (!$this->manifestFile->exists()) {
            throw new \RuntimeException('wpackage.json does not exist. Run wpm init first.');
        }

        $lock = $this->lockFile->read();
        $composerConfiguration = $this->composer->configuration();
        $types = $type === null ? [PackageType::Plugin, PackageType::Theme] : [$type];
        $discovered = [];

        foreach ($types as $packageType) {
            $section = $packageType->manifestSection();
            $directory = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web'
                . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . $packageType->contentDirectory();
            $names = [];

            if (is_dir($directory) && is_readable($directory)) {
                foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $entry) {
                    if ($entry->isLink() || !$entry->isDir()) {
                        continue;
                    }

                    $name = $entry->getFilename();
                    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) !== 1 || str_contains($name, '..')) {
                        $output->writeln(sprintf('<comment>Skipping %s directory "%s": invalid package name.</comment>', $packageType->value, $name));
                        continue;
                    }

                    if (is_array($lock[$section] ?? null) && array_key_exists($name, $lock[$section])) {
                        continue;
                    }

                    $composerPackage = $packageType->composerNamespace() . '/' . $name;
                    $requiredByComposer = false;
                    foreach (['require', 'require-dev'] as $requireSection) {
                        if (array_key_exists($composerPackage, $composerConfiguration[$requireSection] ?? [])) {
                            $requiredByComposer = true;
                            break;
                        }
                    }
                    if ($requiredByComposer) {
                        continue;
                    }

                    if ($this->versionReader->read($packageType, $entry->getPathname()) === null) {
                        $output->writeln(sprintf(
                            '<comment>Skipping %s %s: could not read a valid name and version.</comment>',
                            $packageType->value,
                            $name
                        ));
                        continue;
                    }

                    $names[] = $name;
                }
            }

            sort($names);
            $discovered[$packageType->value] = $names;
        }

        return $discovered;
    }

    public function import(
        PackageType $type,
        array $names,
        bool $force,
        callable $confirm,
        OutputInterface $output
    ): bool {
        if (!$this->manifestFile->exists()) {
            $output->writeln('<error>wpackage.json does not exist. Run wpm init first.</error>');

            return false;
        }

        if ($names === []) {
            $output->writeln('<error>Specify at least one package name.</error>');

            return false;
        }

        try {
            $manifest = $this->manifestFile->read();
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }

        $successful = true;
        foreach ($names as $name) {
            try {
                $manifest = $this->importOne($type, $name, $manifest, $force, $confirm, $output);
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s: %s</error>', $name, $exception->getMessage()));
                $successful = false;
            }
        }

        if ($successful) {
            $output->writeln(sprintf('All %s packages imported successfully.', $type->value));
        } else {
            $output->writeln(sprintf('One or more %s packages could not be imported.', $type->value));
        }

        return $successful;
    }

    private function importOne(
        PackageType $type,
        string $name,
        Manifest $manifest,
        bool $force,
        callable $confirm,
        OutputInterface $output
    ): Manifest {
        $this->validateName($name);
        $section = $type->manifestSection();
        $targetDir = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web'
            . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . $type->contentDirectory()
            . DIRECTORY_SEPARATOR . $name;

        if (is_link($targetDir)) {
            throw new \RuntimeException(sprintf('%s is a symbolic link; refusing to import it.', $targetDir));
        }
        if (!is_dir($targetDir)) {
            throw new \RuntimeException(sprintf('Package directory %s does not exist.', $targetDir));
        }

        $version = $this->versionReader->read($type, $targetDir);
        if ($version === null) {
            throw new \RuntimeException(sprintf('Could not read a valid %s name and version from %s.', $type->value, $targetDir));
        }

        $lockEntry = $this->lockFile->read()[$section][$name] ?? null;
        if (is_array($lockEntry) && !LockFile::isFilesSource($lockEntry)) {
            throw new \RuntimeException(sprintf('%s is already managed by another source; source switching is not supported.', $name));
        }

        $composerPackage = $type->composerNamespace() . '/' . $name;
        $composerConfiguration = $this->composer->configuration();
        foreach (['require', 'require-dev'] as $requireSection) {
            if (array_key_exists($composerPackage, $composerConfiguration[$requireSection] ?? [])) {
                throw new \RuntimeException(sprintf(
                    '%s is required by Composer as %s. Use wpm install %s %s to manage it through Composer.',
                    $name,
                    $composerPackage,
                    $type->value,
                    $name
                ));
            }
        }

        $hash = $this->fileChecksums->hash($targetDir);
        if (is_array($lockEntry)) {
            $baseline = $lockEntry['hash'] ?? null;
            $unverifiable = !is_string($baseline);
            $hasLocalChanges = $unverifiable || $baseline !== $hash;
            if ($hasLocalChanges) {
                $output->writeln(sprintf(
                    '<comment>%s: files in %s differ from the previously imported package.</comment>',
                    $name,
                    $targetDir
                ));
                if ($unverifiable) {
                    $output->writeln('  The existing lock entry has no hash; the package cannot be verified.');
                }
                if (!$force && !$confirm(sprintf('Import the current files for %s?', $name))) {
                    throw new \RuntimeException('Import declined; manifest and lock file were left unchanged.');
                }
            }
        }

        $manifestPackages = $manifest->{$section};
        $manifestPackages[$name] ??= '*';
        ksort($manifestPackages);
        $manifest = $manifest->withPackages($section, $manifestPackages);
        $this->manifestFile->save($manifest);
        $this->lockFile->updatePackage($section, $name, [
            'source' => LockFile::SOURCE_FILES,
            'version' => $version,
            'hash' => $hash,
        ]);

        $output->writeln(sprintf('Imported %s %s (%s). No files were changed.', $type->value, $name, $version));
        if ($manifest->production?->ssh === null) {
            $output->writeln('  No production.ssh is configured; updates must be provided from a local ZIP archive.');
        } else {
            $output->writeln('  Future updates will be fetched from production (production.ssh).');
        }

        return $manifest;
    }

    private function validateName(string $name): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) !== 1 || str_contains($name, '..')) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid plugin or theme directory name.', $name));
        }
    }
}