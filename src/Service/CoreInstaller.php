<?php

declare(strict_types=1);

namespace Wpm\Service;

use Composer\Semver\VersionParser;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Environment\WordPressDetector;
use Wpm\Infrastructure\Composer;
use Wpm\Lock\LockFile;
use Wpm\Manifest\Manifest;
use Wpm\Manifest\ManifestFile;

final class CoreInstaller
{
    private const PACKAGE = 'roots/wordpress-no-content';

    private readonly ManifestFile $manifestFile;
    private readonly LockFile $lockFile;
    private readonly Composer $composer;
    private readonly Filesystem $filesystem;
    private readonly WordPressDetector $wordpressDetector;
    private readonly MaintenanceMode $maintenanceMode;

    public function __construct(private readonly string $projectDir)
    {
        $this->manifestFile = new ManifestFile($projectDir);
        $this->lockFile = new LockFile($projectDir);
        $this->composer = new Composer($projectDir);
        $this->filesystem = new Filesystem();
        $this->wordpressDetector = new WordPressDetector($projectDir);
        $this->maintenanceMode = new MaintenanceMode($this->filesystem);
    }

    public function install(?string $requestedConstraint, OutputInterface $output): void
    {
        if (!$this->manifestFile->exists()) {
            throw new \RuntimeException('wpackage.json does not exist. Run wpm init first.');
        }

        $manifest = $this->manifestFile->read();
        $constraint = $requestedConstraint ?? $manifest->core;
        $this->validateConstraint($constraint);

        if ($requestedConstraint !== null && $requestedConstraint !== $manifest->core) {
            $manifest = new Manifest($constraint, $manifest->plugins, $manifest->themes);
            $this->manifestFile->save($manifest);
        }

        if ($this->composer->requiredConstraint(self::PACKAGE) === $constraint) {
            $this->composer->run(['install', '--no-interaction', '--no-progress'], $output);
        } else {
            $this->composer->run(['require', self::PACKAGE . ':' . $constraint, '--no-interaction', '--no-progress'], $output);
        }

        $vendorRoot = rtrim($this->composer->vendorDir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::PACKAGE);
        if (!is_dir($vendorRoot)) {
            throw new \RuntimeException(sprintf('Composer did not install %s in the configured vendor directory.', self::PACKAGE));
        }

        $version = $this->wordpressDetector->detectVersion($vendorRoot);
        if ($version === null) {
            throw new \RuntimeException(sprintf('Could not read the WordPress version from %s.', $vendorRoot));
        }

        foreach (['wp-admin', 'wp-includes'] as $directory) {
            if (!is_dir($vendorRoot . DIRECTORY_SEPARATOR . $directory)) {
                throw new \RuntimeException(sprintf('The WordPress package is missing %s/.', $directory));
            }
        }

        $webDir = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web';
        $previousVersion = $this->wordpressDetector->detectVersion();
        $this->maintenanceMode->run($webDir, $previousVersion !== null, function () use ($vendorRoot, $webDir, $version): void {
            $this->copyCore($vendorRoot, $webDir);
            $this->lockFile->updateCore(self::PACKAGE, $version);
        });

        $output->writeln(sprintf('Installed WordPress core %s.', $version));
        if ($previousVersion !== null && $previousVersion !== $version) {
            $output->writeln('WordPress core files changed. Run `wp core update-db` or visit wp-admin to check for a database update.');
        }
        if (!is_dir($webDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'themes')) {
            $output->writeln('The core package does not include a theme. Install a theme before using WordPress.');
        }
        $output->writeln('If wp-admin/ or wp-includes/ are already tracked by Git, remove them from the index with `git rm -r --cached web/wp-admin web/wp-includes`.');
    }

    public function update(OutputInterface $output): void
    {
        if (!$this->manifestFile->exists()) {
            throw new \RuntimeException('wpackage.json does not exist. Run wpm init first.');
        }

        $manifest = $this->manifestFile->read();
        $this->validateConstraint($manifest->core);

        $lock = $this->lockFile->read();
        $lockEntry = $lock['core'] ?? null;
        if (!is_array($lockEntry) || ($lockEntry['package'] ?? null) !== self::PACKAGE) {
            throw new \RuntimeException('WordPress core is not managed by wpm. Run wpm install core first.');
        }

        if ($this->composer->requiredConstraint(self::PACKAGE) !== $manifest->core) {
            $this->composer->run([
                'require',
                self::PACKAGE . ':' . $manifest->core,
                '--no-update',
                '--no-interaction',
            ], $output);
        }
        $this->composer->run(['update', self::PACKAGE, '--no-interaction', '--no-progress'], $output);

        $vendorRoot = rtrim($this->composer->vendorDir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::PACKAGE);
        if (!is_dir($vendorRoot)) {
            throw new \RuntimeException(sprintf('Composer did not install %s in the configured vendor directory.', self::PACKAGE));
        }

        $version = $this->wordpressDetector->detectVersion($vendorRoot);
        if ($version === null) {
            throw new \RuntimeException(sprintf('Could not read the WordPress version from %s.', $vendorRoot));
        }

        foreach (['wp-admin', 'wp-includes'] as $directory) {
            if (!is_dir($vendorRoot . DIRECTORY_SEPARATOR . $directory)) {
                throw new \RuntimeException(sprintf('The WordPress package is missing %s/.', $directory));
            }
        }

        $webDir = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web';
        $previousVersion = $this->wordpressDetector->detectVersion();
        if (($lockEntry['version'] ?? null) === $version && $previousVersion === $version) {
            $output->writeln(sprintf('WordPress core is already up to date (%s).', $version));

            return;
        }

        $this->maintenanceMode->run($webDir, $previousVersion !== null, function () use ($vendorRoot, $webDir, $version): void {
            $this->copyCore($vendorRoot, $webDir);
            $this->lockFile->updateCore(self::PACKAGE, $version);
        });

        $output->writeln(sprintf('Updated WordPress core to %s.', $version));
        if ($previousVersion !== null && $previousVersion !== $version) {
            $output->writeln('WordPress core files changed. Run `wp core update-db` or visit wp-admin to check for a database update.');
        }
        if (!is_dir($webDir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'themes')) {
            $output->writeln('The core package does not include a theme. Install a theme before using WordPress.');
        }
        $output->writeln('If wp-admin/ or wp-includes/ are already tracked by Git, remove them from the index with `git rm -r --cached web/wp-admin web/wp-includes`.');
    }

    private function validateConstraint(string $constraint): void
    {
        try {
            (new VersionParser())->parseConstraints($constraint);
        } catch (\UnexpectedValueException $exception) {
            throw new \RuntimeException(sprintf('"%s" is not a valid version constraint.', $constraint), 0, $exception);
        }
    }

    private function copyCore(string $vendorRoot, string $webDir): void
    {
        foreach (['wp-admin', 'wp-includes'] as $directory) {
            $this->filesystem->mirror(
                $vendorRoot . DIRECTORY_SEPARATOR . $directory,
                $webDir . DIRECTORY_SEPARATOR . $directory,
                null,
                ['override' => true, 'delete' => true]
            );
            $this->writeGitIgnore($webDir . DIRECTORY_SEPARATOR . $directory . DIRECTORY_SEPARATOR . '.gitignore');
        }

        foreach (new \FilesystemIterator($vendorRoot, \FilesystemIterator::SKIP_DOTS) as $entry) {
            $name = $entry->getFilename();
            if (!$entry->isFile() || in_array($name, ['.maintenance', '.htaccess', 'wp-config.php'], true)) {
                continue;
            }

            $this->filesystem->copy($entry->getPathname(), $webDir . DIRECTORY_SEPARATOR . $name, true);
        }

        $contentDir = $webDir . DIRECTORY_SEPARATOR . 'wp-content';
        if (!is_dir($contentDir)) {
            if (file_exists($contentDir)) {
                throw new \RuntimeException('web/wp-content exists but is not a directory.');
            }
            $this->filesystem->mkdir($contentDir);
        }
    }

    private function writeGitIgnore(string $path): void
    {
        if (file_put_contents($path, "*\n", LOCK_EX) !== 2) {
            throw new \RuntimeException(sprintf('Could not write %s.', $path));
        }
    }
}