<?php

declare(strict_types=1);

namespace Wpm\Infrastructure;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Wpm\Manifest\ManifestFile;

final class Composer
{
    public function __construct(private readonly string $projectDir)
    {
    }

    public function requiredConstraint(string $package): ?string
    {
        $composerJson = $this->readComposerJson();
        $constraint = $composerJson['require'][$package] ?? null;

        return is_string($constraint) ? $constraint : null;
    }

    public function lockedVersion(string $package): ?string
    {
        $path = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'composer.lock';
        if (!is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException(sprintf('Could not read %s.', $path));
        }

        try {
            $lock = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException(sprintf('Invalid composer.lock: %s', $exception->getMessage()), 0, $exception);
        }

        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $lockedPackage) {
            if (($lockedPackage['name'] ?? null) === $package && is_string($lockedPackage['version'] ?? null)) {
                return $lockedPackage['version'];
            }
        }

        return null;
    }

    public function configuration(): array
    {
        return $this->readComposerJson();
    }

    public function configuredVendorDir(): string
    {
        $composerJson = $this->readComposerJson();
        $vendorDir = $composerJson['config']['vendor-dir'] ?? 'vendor';
        if (!is_string($vendorDir) || $vendorDir === '') {
            throw new \RuntimeException('The Composer vendor-dir configuration must be a non-empty path.');
        }

        return rtrim($vendorDir, '/\\');
    }

    public function vendorDir(): string
    {
        $composerJson = $this->readComposerJson();
        $vendorDir = $composerJson['config']['vendor-dir'] ?? 'vendor';
        if (!is_string($vendorDir) || $vendorDir === '') {
            throw new \RuntimeException('The Composer vendor-dir configuration must be a non-empty path.');
        }

        if ($vendorDir[0] === DIRECTORY_SEPARATOR) {
            return $vendorDir;
        }

        return rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $vendorDir;
    }

    public function run(array $arguments, OutputInterface $output): void
    {
        $binary = $this->findBinary();
        $process = new Process(array_merge([$binary], $arguments), $this->projectDir);
        $process->setTimeout(null);
        try {
            $process->run(static function (string $type, string $buffer) use ($output): void {
                $output->write($buffer);
            });
        } catch (ProcessStartFailedException $exception) {
            throw $this->composerUnavailable($exception);
        }

        if (!$process->isSuccessful()) {
            if (in_array($process->getExitCode(), [126, 127], true)) {
                throw $this->composerUnavailable();
            }

            throw new \RuntimeException(sprintf('Composer failed with exit code %d.', $process->getExitCode()));
        }
    }

    /**
     * Composer is looked up in this order: `composer` in PATH, WPM_COMPOSER, production.composer from wpackage.json.
     */
    private function findBinary(): string
    {
        $binary = (new ExecutableFinder())->find('composer');
        if ($binary !== null) {
            return $binary;
        }

        foreach ([$this->environmentBinary(), $this->productionBinary()] as $candidate) {
            if ($candidate === null) {
                continue;
            }
            if (!str_contains($candidate, DIRECTORY_SEPARATOR)) {
                $candidate = (new ExecutableFinder())->find($candidate);
                if ($candidate === null) {
                    continue;
                }
            }
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        throw $this->composerUnavailable();
    }

    private function environmentBinary(): ?string
    {
        $configuredBinary = getenv('WPM_COMPOSER');

        return $configuredBinary !== false && $configuredBinary !== '' ? $configuredBinary : null;
    }

    private function productionBinary(): ?string
    {
        $manifestFile = new ManifestFile($this->projectDir);
        if (!$manifestFile->exists()) {
            return null;
        }

        try {
            return $manifestFile->read()->production?->composer;
        } catch (\Throwable) {
            return null;
        }
    }

    private function composerUnavailable(?\Throwable $previous = null): \RuntimeException
    {
        return new \RuntimeException(
            "Composer executable could not be found or is not executable.\n"
            . "wpm looks for `composer` in your PATH, then WPM_COMPOSER, then production.composer in wpackage.json.\n"
            . "Add Composer to your PATH or set WPM_COMPOSER to its full path. For example:\n"
            . "  export WPM_COMPOSER=/path/to/composer      (bash)\n"
            . "  setenv WPM_COMPOSER /path/to/composer     (tcsh)\n"
            . 'Shell aliases are not available to wpm.',
            0,
            $previous
        );
    }

    private function readComposerJson(): array
    {
        $path = rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'composer.json';
        if (!is_file($path)) {
            return [];
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException(sprintf('Could not read %s.', $path));
        }

        try {
            $composerJson = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException(sprintf('Invalid composer.json: %s', $exception->getMessage()), 0, $exception);
        }

        if (!is_array($composerJson)) {
            throw new \RuntimeException('Invalid composer.json: expected a JSON object.');
        }

        return $composerJson;
    }
}