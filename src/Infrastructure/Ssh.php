<?php

declare(strict_types=1);

namespace Wpm\Infrastructure;

use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class Ssh
{
    private readonly string $binary;

    public function __construct(private readonly string $projectDir)
    {
        $configuredBinary = getenv('WPM_SSH');
        $this->binary = $configuredBinary !== false && $configuredBinary !== '' ? $configuredBinary : 'ssh';
    }

    /** @return array{int, string, string} */
    public function run(string $host, string $remoteCommand, string $stdin): array
    {
        $process = new Process([$this->findBinary(), '-o', 'BatchMode=yes', $host, $remoteCommand], $this->projectDir);
        $process->setTimeout(null);
        $process->setInput($stdin);

        try {
            $process->run();
        } catch (ProcessStartFailedException $exception) {
            throw $this->sshUnavailable($exception);
        }

        return [$process->getExitCode() ?? 1, $process->getOutput(), $process->getErrorOutput()];
    }

    /** @return array{int, string} Exit code and standard error. */
    public function download(string $host, string $remoteCommand, string $localFile): array
    {
        $command = escapeshellarg($this->findBinary())
            . ' -o ' . escapeshellarg('BatchMode=yes')
            . ' ' . escapeshellarg($host)
            . ' ' . escapeshellarg($remoteCommand)
            . ' > ' . escapeshellarg($localFile);
        $process = Process::fromShellCommandline($command, $this->projectDir);
        $process->setTimeout(null);

        try {
            $process->run();
        } catch (ProcessStartFailedException $exception) {
            throw $this->sshUnavailable($exception);
        }

        return [$process->getExitCode() ?? 1, $process->getErrorOutput()];
    }

    private function findBinary(): string
    {
        if (str_contains($this->binary, DIRECTORY_SEPARATOR)) {
            if (is_file($this->binary) && is_executable($this->binary)) {
                return $this->binary;
            }

            throw $this->sshUnavailable();
        }

        $binary = (new ExecutableFinder())->find($this->binary);
        if ($binary === null) {
            throw $this->sshUnavailable();
        }

        return $binary;
    }

    private function sshUnavailable(?\Throwable $previous = null): \RuntimeException
    {
        return new \RuntimeException(
            "SSH executable could not be found or is not executable.\n"
            . "Add SSH to your PATH or set WPM_SSH to its full path. Shell aliases are not available to wpm.",
            0,
            $previous
        );
    }
}