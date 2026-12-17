<?php

declare(strict_types=1);

namespace Wpm\Service;

use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Infrastructure\Ssh;
use Wpm\Package\PackageType;

final class ProductionZipUpdater
{
    private const BEGIN_MARKER = 'WPM_PRODUCTION_UPDATE_RESULT_START';
    private const END_MARKER = 'WPM_PRODUCTION_UPDATE_RESULT_END';

    private readonly Ssh $ssh;
    private readonly Filesystem $filesystem;

    public function __construct(private readonly string $projectDir)
    {
        $this->ssh = new Ssh($projectDir);
        $this->filesystem = new Filesystem();
    }

    /**
     * @param array<array{type: PackageType, name: string, version?: string}> $packages
     */
    public function update(array $packages, string $productionSsh, bool $force, callable $confirm, OutputInterface $output): bool
    {
        if ($packages === []) {
            return true;
        }

        [$host, $remoteProjectDir] = $this->parseLocation($productionSsh);
        $requests = [];
        foreach ($packages as $package) {
            $name = $package['name'];
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) !== 1 || str_contains($name, '..')) {
                $output->writeln(sprintf('<error>%s: invalid package directory name for production update.</error>', $name));

                return false;
            }
            $requests[] = $package['type']->value . ':' . $name;
        }

        $script = file_get_contents(dirname(__DIR__, 2) . '/resources/production-fetch-updates.php');
        if ($script === false) {
            $output->writeln('<error>Could not read the production update script.</error>');

            return false;
        }

        $remoteScript = 'cd ' . escapeshellarg($remoteProjectDir)
            . ' || exit 96; [ -x vendor/bin/wp ] || exit 97; '
            . 'exec vendor/bin/wp --path=web eval-file - "$@"';
        $remoteCommand = 'sh -c ' . escapeshellarg($remoteScript)
            . ' wpm ' . implode(' ', array_map('escapeshellarg', $requests));

        try {
            [$exitCode, $stdout, $stderr] = $this->ssh->run($host, $remoteCommand, $script);
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>Could not contact the production server: %s</error>', $exception->getMessage()));

            return false;
        }

        if ($exitCode !== 0) {
            $message = match ($exitCode) {
                96 => 'Could not change to the configured production project directory.',
                97 => sprintf(
                    'wp-cli was not found at %s/vendor/bin/wp on the production server. Run "composer require wp-cli/wp-cli-bundle" locally, commit, and deploy.',
                    $remoteProjectDir
                ),
                255 => 'SSH could not connect to the production server. Check SSH access and the configured host.',
                default => sprintf('The production wp-cli command failed with exit code %d.', $exitCode),
            };
            $output->writeln('<error>' . $message . '</error>');
            if (trim($stderr) !== '') {
                $output->writeln(trim($stderr));
            }

            return false;
        }

        try {
            $results = $this->parseResults($stdout);
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>Could not read production update results: %s</error>', $exception->getMessage()));
            if (trim($stderr) !== '') {
                $output->writeln(trim($stderr));
            }

            return false;
        }

        $this->writeSshDiagnostics($output, $stderr);

        $successful = true;
        foreach ($packages as $package) {
            $type = $package['type'];
            $name = $package['name'];
            $key = $type->value . ':' . $name;
            $result = $results[$key] ?? null;
            if (!is_array($result) || !is_string($result['status'] ?? null)) {
                $output->writeln(sprintf('<error>%s: the production server returned no update result.</error>', $name));
                $successful = false;
                continue;
            }

            if ($result['status'] === 'error') {
                $message = is_string($result['message'] ?? null) ? $result['message'] : 'Production update failed.';
                $output->writeln(sprintf('<error>%s: %s</error>', $name, $message));
                $successful = false;
                continue;
            }

            if ($result['status'] === 'current') {
                $version = is_string($result['version'] ?? null) ? $result['version'] : null;
                $output->writeln(sprintf(
                    '%s %s is already up to date on production%s.',
                    ucfirst($type->value),
                    $name,
                    $version === null ? '' : ' (' . $version . ')'
                ), OutputInterface::VERBOSITY_VERBOSE);
                if ($version !== null && isset($package['version']) && $package['version'] !== $version) {
                    $output->writeln(sprintf(
                        '<comment>%s: production has version %s, while wpackage-lock.json records %s.</comment>',
                        $name,
                        $version,
                        $package['version']
                    ));
                }
                continue;
            }

            if ($result['status'] !== 'update' || !is_string($result['path'] ?? null) || !is_string($result['version'] ?? null)) {
                $output->writeln(sprintf('<error>%s: the production server returned an invalid update result.</error>', $name));
                $successful = false;
                continue;
            }

            $localArchive = tempnam(sys_get_temp_dir(), 'wpm-production-');
            if ($localArchive === false) {
                $output->writeln(sprintf('<error>%s: could not create a local temporary archive.</error>', $name));
                $successful = false;
                continue;
            }

            try {
                $cleanup = 'if cat ' . escapeshellarg($result['path'])
                    . '; then status=0; else status=$?; fi; rm -f -- ' . escapeshellarg($result['path'])
                    . '; exit "$status"';
                $remoteCleanupCommand = 'sh -c ' . escapeshellarg($cleanup) . ' wpm';
                [$downloadExitCode, $downloadError] = $this->ssh->download($host, $remoteCleanupCommand, $localArchive);
                if ($downloadExitCode !== 0) {
                    throw new \RuntimeException(trim($downloadError) ?: sprintf('SSH download failed with exit code %d.', $downloadExitCode));
                }
                $this->writeSshDiagnostics($output, $downloadError);

                $installed = (new ZipPackageInstaller($this->projectDir))->install(
                    $type,
                    [$localArchive],
                    $name,
                    $force,
                    $confirm,
                    $output
                );
                if (!$installed) {
                    $successful = false;
                }
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s: %s</error>', $name, $exception->getMessage()));
                $successful = false;
            } finally {
                $this->filesystem->remove($localArchive);
            }
        }

        return $successful;
    }

    private function writeSshDiagnostics(OutputInterface $output, string $stderr): void
    {
        if ($output->getVerbosity() < OutputInterface::VERBOSITY_VERY_VERBOSE || trim($stderr) === '') {
            return;
        }

        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $errorOutput->writeln(trim($stderr), OutputInterface::VERBOSITY_VERY_VERBOSE);
    }

    /** @return array{string, string} */
    private function parseLocation(string $location): array
    {
        $separator = strpos($location, ':');
        if ($separator === false) {
            throw new \RuntimeException('The production SSH location is invalid.');
        }

        return [substr($location, 0, $separator), substr($location, $separator + 1)];
    }

    private function parseResults(string $output): array
    {
        $pattern = '/' . preg_quote(self::BEGIN_MARKER, '/') . '\s*(.*?)\s*' . preg_quote(self::END_MARKER, '/') . '/s';
        if (preg_match_all($pattern, $output, $matches) < 1) {
            throw new \RuntimeException('The expected result markers were not found in wp-cli output.');
        }

        $json = end($matches[1]);
        $results = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($results)) {
            throw new \RuntimeException('The production result payload must be a JSON object.');
        }

        return $results;
    }
}