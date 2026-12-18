<?php

declare(strict_types=1);

namespace Wpm\Infrastructure;

use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Process\Process;

final class WpCli
{
    public function __construct(private readonly string $projectDir)
    {
    }

    /** Runs the explicitly requested wp-cli command without filtering its output. */
    public function run(array $arguments, OutputInterface $output): int
    {
        $binary = (new Composer($this->projectDir))->vendorDir() . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'wp';
        if (!is_file($binary) || !is_executable($binary)) {
            throw new \RuntimeException(sprintf(
                "wp-cli was not found or is not executable at %s. Run `wpm init` or install it with `composer require wp-cli/wp-cli-bundle`.",
                $binary
            ));
        }

        if (!$this->hasPathArgument($arguments)) {
            array_unshift($arguments, '--path=web');
        }

        $command = array_merge([$binary], array_values($arguments));
        if ($this->usesStandardOutputStream($output)) {
            return $this->runInheritingOutput($command);
        }

        return $this->runCapturingOutput($command, $output);
    }

    /** @return array{int, string}|null */
    public function capture(array $arguments): ?array
    {
        $binary = (new Composer($this->projectDir))->vendorDir() . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'wp';
        if (!is_file($binary) || !is_executable($binary)) {
            return null;
        }

        if (!$this->hasPathArgument($arguments)) {
            array_unshift($arguments, '--path=web');
        }

        $process = new Process(array_merge([$binary], array_values($arguments)), $this->projectDir);
        $process->setTimeout(null);
        $process->run();

        return [$process->getExitCode() ?? 1, $process->getOutput()];
    }

    private function hasPathArgument(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if ($argument === '--') {
                return false;
            }
            if ($argument === '--path' || str_starts_with($argument, '--path=')) {
                return true;
            }
        }

        return false;
    }

    private function usesStandardOutputStream(OutputInterface $output): bool
    {
        if (!$output instanceof StreamOutput) {
            return false;
        }

        return (stream_get_meta_data($output->getStream())['uri'] ?? null) === 'php://stdout';
    }

    private function runInheritingOutput(array $command): int
    {
        $descriptors = [
            0 => ['file', 'php://stdin', 'r'],
            1 => ['file', 'php://stdout', 'w'],
            2 => ['file', 'php://stderr', 'w'],
        ];
        $process = @proc_open($command, $descriptors, $pipes, $this->projectDir, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start wp-cli.');
        }

        return proc_close($process);
    }

    private function runCapturingOutput(array $command, OutputInterface $output): int
    {
        $descriptors = [
            0 => ['file', 'php://stdin', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($command, $descriptors, $pipes, $this->projectDir, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start wp-cli.');
        }

        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        while ($pipes !== []) {
            $read = array_values($pipes);
            $write = $except = null;
            if (@stream_select($read, $write, $except, null) === false) {
                break;
            }

            foreach ($read as $pipe) {
                $buffer = fread($pipe, 8192);
                if ($buffer !== false && $buffer !== '') {
                    ($pipe === $pipes[2] ? $errorOutput : $output)->write($buffer, false, OutputInterface::OUTPUT_RAW);
                }

                if (feof($pipe)) {
                    fclose($pipe);
                    unset($pipes[array_search($pipe, $pipes, true)]);
                }
            }
        }

        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        return proc_close($process);
    }
}