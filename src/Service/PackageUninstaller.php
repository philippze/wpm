<?php

declare(strict_types=1);

namespace Wpm\Service;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Infrastructure\Composer;
use Wpm\Infrastructure\FileChecksums;
use Wpm\Lock\LockFile;
use Wpm\Manifest\ManifestFile;
use Wpm\Package\PackageType;

final class PackageUninstaller
{
    private readonly ManifestFile $manifestFile;
    private readonly LockFile $lockFile;
    private readonly Composer $composer;
    private readonly Filesystem $filesystem;
    private readonly FileChecksums $fileChecksums;
    private readonly ActivePackageChecker $activePackageChecker;

    public function __construct(private readonly string $projectDir)
    {
        $this->manifestFile = new ManifestFile($projectDir);
        $this->lockFile = new LockFile($projectDir);
        $this->composer = new Composer($projectDir);
        $this->filesystem = new Filesystem();
        $this->fileChecksums = new FileChecksums();
        $this->activePackageChecker = new ActivePackageChecker($projectDir);
    }

    public function uninstall(
        PackageType $type,
        string $name,
        bool $force,
        callable $confirm,
        OutputInterface $output
    ): bool {
        $this->validateName($name);
        if (!$this->manifestFile->exists()) {
            throw new \RuntimeException('wpackage.json does not exist. Run wpm init first.');
        }

        $manifest = $this->manifestFile->read();
        $section = $type->manifestSection();
        $lock = $this->lockFile->read();
        $entry = $lock[$section][$name] ?? null;
        if (!array_key_exists($name, $manifest->{$section}) || !is_array($entry)) {
            throw new \RuntimeException(sprintf('%s is not managed by wpm.', $name));
        }

        $webDir = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web';
        $targetDir = $webDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR
            . $type->contentDirectory() . DIRECTORY_SEPARATOR . $name;
        if (is_link($targetDir)) {
            throw new \RuntimeException(sprintf('%s is a symbolic link; refusing to remove it.', $targetDir));
        }
        if (file_exists($targetDir) && !is_dir($targetDir)) {
            throw new \RuntimeException(sprintf('%s exists but is not a directory.', $targetDir));
        }

        if (is_dir($targetDir)) {
            $activeNames = $this->activePackageChecker->activeNames($type);
            if ($activeNames === null) {
                $output->writeln(sprintf('<comment>Could not check whether %s is active; wp-cli or the WordPress database is unavailable.</comment>', $name));
            } elseif (in_array($name, $activeNames, true)) {
                if ($type === PackageType::Theme && !$force) {
                    throw new \RuntimeException(sprintf('%s is the active theme or its parent. Switch themes first, or use --force to remove it anyway.', $name));
                }

                if ($type === PackageType::Plugin) {
                    $output->writeln(sprintf('<comment>%s is active. Removing its files does not deactivate it.</comment>', $name));
                    if (!$force && !$confirm(sprintf('Remove active plugin %s?', $name))) {
                        throw new \RuntimeException('Uninstall declined; the package was left unchanged.');
                    }
                } else {
                    $output->writeln(sprintf('<comment>%s is the active theme or its parent; --force overrides this safety check.</comment>', $name));
                }
            }

            $baseline = $entry['hash'] ?? null;
            if (!is_string($baseline) || $baseline !== $this->fileChecksums->hash($targetDir)) {
                $output->writeln(sprintf('<comment>%s: files in %s differ from the lock-file hash or cannot be verified.</comment>', $name, $targetDir));
                if (!$force && !$confirm(sprintf('Remove changed files for %s?', $name))) {
                    throw new \RuntimeException('Uninstall declined; the package was left unchanged.');
                }
            }
        } else {
            $output->writeln(sprintf('<comment>%s is already missing from the WordPress tree.</comment>', $name));
        }

        $source = $entry['source'] ?? 'composer';
        $package = $entry['package'] ?? ($type->composerNamespace() . '/' . $name);
        if ($source === 'composer' && (!is_string($package) || $package !== $type->composerNamespace() . '/' . $name)) {
            throw new \RuntimeException(sprintf('The Composer package recorded for %s is invalid.', $name));
        }

        $composerSnapshot = $this->snapshotComposerFiles();
        $manifestSnapshot = file_get_contents($this->manifestFile->getPath());
        $lockSnapshot = is_file($this->lockFile->getPath()) ? file_get_contents($this->lockFile->getPath()) : null;
        if ($manifestSnapshot === false || $lockSnapshot === false) {
            throw new \RuntimeException('Could not snapshot the project files before uninstalling.');
        }

        try {
            if ($source === 'composer' && $this->composer->requiredConstraint($package) !== null) {
                $this->composer->run(['remove', $package, '--no-interaction', '--no-progress'], $output);
            }

            if (is_dir($targetDir)) {
                $this->filesystem->remove($targetDir);
            }

            $manifestPackages = $manifest->{$section};
            unset($manifestPackages[$name]);
            ksort($manifestPackages);
            $this->manifestFile->save($manifest->withPackages($section, $manifestPackages));

            $tombstone = ['source' => $source];
            foreach (['package', 'version', 'hash'] as $key) {
                if (is_string($entry[$key] ?? null)) {
                    $tombstone[$key] = $entry[$key];
                }
            }
            $this->lockFile->removePackage($section, $name, $tombstone);
        } catch (\Throwable $exception) {
            $this->restoreComposerFiles($composerSnapshot);
            $this->restoreFile($this->manifestFile->getPath(), $manifestSnapshot);
            if ($lockSnapshot === null) {
                if (is_file($this->lockFile->getPath())) {
                    @unlink($this->lockFile->getPath());
                }
            } else {
                $this->restoreFile($this->lockFile->getPath(), $lockSnapshot);
            }

            throw $exception;
        }

        $output->writeln(sprintf('Uninstalled %s %s.', $type->value, $name));
        if (LockFile::isFilesSource($entry)) {
            $output->writeln(sprintf('Commit the deletion of web/wp-content/%s/%s in Git.', $type->contentDirectory(), $name));
        }

        return true;
    }

    private function validateName(string $name): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) !== 1 || str_contains($name, '..')) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid plugin or theme directory name.', $name));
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
            } else {
                $this->restoreFile($path, $contents);
            }
        }
    }

    private function restoreFile(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
            throw new \RuntimeException(sprintf('Could not restore %s.', $path));
        }
    }
}