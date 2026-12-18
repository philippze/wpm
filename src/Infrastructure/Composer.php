<?php

declare(strict_types=1);

namespace Wpm\Infrastructure;

use Symfony\Component\Console\Output\ConsoleOutputInterface;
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
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $command = array_merge([$binary], $arguments);
        if ($output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG) {
            $errorOutput->writeln(sprintf('Using Composer executable: %s', $binary), OutputInterface::VERBOSITY_DEBUG);
            array_splice($command, 1, 0, ['-vvv']);
        }

        $process = new Process($command, $this->projectDir);
        $process->setTimeout(null);
        $streamOutput = $output->getVerbosity() >= OutputInterface::VERBOSITY_VERY_VERBOSE;
        if ($streamOutput) {
            $errorOutput->writeln(sprintf('Running Composer: %s', $process->getCommandLine()), OutputInterface::VERBOSITY_VERY_VERBOSE);
        }
        $bufferedOutput = '';
        $startedAt = microtime(true);
        try {
            $process->run(static function (string $type, string $buffer) use ($errorOutput, $output, $streamOutput, &$bufferedOutput): void {
                if (!$streamOutput) {
                    $bufferedOutput .= $buffer;

                    return;
                }

                $target = $type === Process::ERR ? $errorOutput : $output;
                $target->write($buffer, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_VERY_VERBOSE);
            });
        } catch (ProcessStartFailedException $exception) {
            throw $this->composerUnavailable($exception);
        }

        $exitCode = $process->getExitCode() ?? 1;
        if ($streamOutput) {
            $errorOutput->writeln(sprintf('Composer exited with code %d in %.2f seconds.', $exitCode, microtime(true) - $startedAt), OutputInterface::VERBOSITY_VERY_VERBOSE);
        }

        if (!$process->isSuccessful()) {
            if (!$streamOutput) {
                $this->writeFailureOutput($errorOutput, $bufferedOutput);
            }

            if (in_array($exitCode, [126, 127], true)) {
                throw $this->composerUnavailable();
            }

            throw new \RuntimeException(sprintf('Composer failed with exit code %d.', $exitCode));
        }
    }

    private function writeFailureOutput(OutputInterface $output, string $bufferedOutput): void
    {
        if ($bufferedOutput === '') {
            return;
        }

        $lines = preg_split('/\r\n|\r|\n/', rtrim($bufferedOutput, "\r\n")) ?: [];
        if (count($lines) > 50) {
            $bufferedOutput = "Composer output truncated to the last 50 lines. Run again with -vv to see the full output.\n"
                . implode(PHP_EOL, array_slice($lines, -50)) . PHP_EOL;
        }

        $output->write($bufferedOutput, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
        if (!str_ends_with($bufferedOutput, "\n")) {
            $output->writeln('', OutputInterface::VERBOSITY_QUIET);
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

    private function composerUnavailable(?\Throwable $previous = null): ComposerUnavailableException
    {
        return new ComposerUnavailableException(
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