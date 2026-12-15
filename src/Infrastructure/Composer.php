<?php

declare(strict_types=1);

namespace Wpm\Infrastructure;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

final class Composer
{
    private readonly string $binary;

    public function __construct(private readonly string $projectDir)
    {
        $configuredBinary = getenv('WPM_COMPOSER');
        $this->binary = $configuredBinary !== false && $configuredBinary !== '' ? $configuredBinary : 'composer';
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
        $process = new Process(array_merge([$this->binary], $arguments), $this->projectDir);
        $process->setTimeout(null);
        $process->run(static function (string $type, string $buffer) use ($output): void {
            $output->write($buffer);
        });

        if (!$process->isSuccessful()) {
            throw new \RuntimeException(sprintf('Composer failed with exit code %d.', $process->getExitCode()));
        }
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