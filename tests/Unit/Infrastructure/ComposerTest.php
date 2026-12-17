<?php

declare(strict_types=1);

namespace Wpm\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Wpm\Infrastructure\Composer;

final class ComposerTest extends TestCase
{
    private string|false $originalComposer;
    private string|false $originalPath;
    private string $projectDir;

    protected function setUp(): void
    {
        $this->originalComposer = getenv('WPM_COMPOSER');
        $this->originalPath = getenv('PATH');
        $this->projectDir = sys_get_temp_dir() . '/wpm-composer-test-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir);
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment('WPM_COMPOSER', $this->originalComposer);
        $this->restoreEnvironment('PATH', $this->originalPath);

        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->projectDir);
    }

    public function testReportsMissingConfiguredComposerPath(): void
    {
        putenv('PATH=');
        putenv('WPM_COMPOSER=' . $this->projectDir . '/missing-composer');

        $this->expectComposerUnavailable();
    }

    public function testReportsNonExecutableConfiguredComposerPath(): void
    {
        $path = $this->projectDir . '/composer';
        file_put_contents($path, "#!/bin/sh\nexit 0\n");
        chmod($path, 0644);
        putenv('PATH=');
        putenv('WPM_COMPOSER=' . $path);

        $this->expectComposerUnavailable();
    }

    public function testReportsMissingComposerFromPath(): void
    {
        putenv('WPM_COMPOSER');
        putenv('PATH=');

        $this->expectComposerUnavailable();
    }

    public function testUsesHelpfulMessageWhenComposerExitsWithNotFoundCode(): void
    {
        $path = $this->projectDir . '/composer';
        file_put_contents($path, "#!/bin/sh\nexit 127\n");
        chmod($path, 0755);
        putenv('PATH=');
        putenv('WPM_COMPOSER=' . $path);

        try {
            (new Composer($this->projectDir))->run([], new BufferedOutput());
            self::fail('Expected Composer execution to fail.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be found or is not executable', $exception->getMessage());
            self::assertStringContainsString('WPM_COMPOSER', $exception->getMessage());
            self::assertStringContainsString('aliases are not available', $exception->getMessage());
        }
    }

    public function testPrefersComposerFromPathOverWpmComposer(): void
    {
        $binDir = $this->projectDir . '/bin';
        mkdir($binDir);
        $this->writeScript($binDir . '/composer', 'path');
        $this->writeScript($this->projectDir . '/env-composer', 'env');
        putenv('PATH=' . $binDir);
        putenv('WPM_COMPOSER=' . $this->projectDir . '/env-composer');

        self::assertStringContainsString("path\n", $this->runComposer());
    }

    public function testFallsBackToWpmComposerWhenPathHasNoComposer(): void
    {
        $this->writeScript($this->projectDir . '/env-composer', 'env');
        $this->writeProductionManifest($this->projectDir . '/production-composer');
        $this->writeScript($this->projectDir . '/production-composer', 'production');
        putenv('PATH=');
        putenv('WPM_COMPOSER=' . $this->projectDir . '/env-composer');

        self::assertStringContainsString("env\n", $this->runComposer());
    }

    public function testFallsBackToProductionComposer(): void
    {
        $this->writeScript($this->projectDir . '/production-composer', 'production');
        $this->writeProductionManifest($this->projectDir . '/production-composer');
        putenv('PATH=');
        putenv('WPM_COMPOSER=' . $this->projectDir . '/missing-composer');

        self::assertStringContainsString("production\n", $this->runComposer());
    }

    public function testSuppressesComposerOutputAtNormalVerbosity(): void
    {
        $this->writeScript($this->projectDir . '/composer', 'quiet');
        putenv('PATH=');
        putenv('WPM_COMPOSER=' . $this->projectDir . '/composer');
        $output = new BufferedOutput();

        (new Composer($this->projectDir))->run([], $output);

        self::assertSame('', $output->fetch());
    }

    public function testShowsComposerOutputWhenCommandFailsAtQuietVerbosity(): void
    {
        $path = $this->projectDir . '/composer';
        file_put_contents($path, "#!/bin/sh\nprintf 'standard output\\n'\nprintf 'standard error\\n' >&2\nexit 23\n");
        chmod($path, 0755);
        putenv('PATH=');
        putenv('WPM_COMPOSER=' . $path);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);

        try {
            (new Composer($this->projectDir))->run([], $output);
            self::fail('Expected Composer execution to fail.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('exit code 23', $exception->getMessage());
        }

        $display = $output->fetch();
        self::assertStringContainsString('standard output', $display);
        self::assertStringContainsString('standard error', $display);
    }

    public function testShowsOnlyTheLastFiftyLinesOfComposerOutputOnFailure(): void
    {
        $path = $this->projectDir . '/composer';
        file_put_contents($path, "#!/bin/sh\ni=1\nwhile [ \"\$i\" -le 55 ]; do printf 'line-%s\\n' \"\$i\"; i=\$((i + 1)); done\nexit 1\n");
        chmod($path, 0755);
        putenv('PATH=');
        putenv('WPM_COMPOSER=' . $path);
        $output = new BufferedOutput();

        try {
            (new Composer($this->projectDir))->run([], $output);
            self::fail('Expected Composer execution to fail.');
        } catch (\RuntimeException) {
        }

        $display = $output->fetch();
        self::assertStringContainsString('Run again with -vv', $display);
        self::assertStringNotContainsString('line-5' . PHP_EOL, $display);
        self::assertStringContainsString('line-6' . PHP_EOL, $display);
        self::assertStringContainsString('line-55', $display);
    }

    public function testPassesDebugVerbosityToComposer(): void
    {
        $path = $this->projectDir . '/composer';
        file_put_contents($path, "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");
        chmod($path, 0755);
        putenv('PATH=');
        putenv('WPM_COMPOSER=' . $path);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_DEBUG);

        (new Composer($this->projectDir))->run(['show'], $output);

        $display = $output->fetch();
        self::assertStringContainsString('-vvv' . PHP_EOL . 'show' . PHP_EOL, $display);
        self::assertStringContainsString('Using Composer executable: ' . $path, $display);
    }

    public function testIgnoresMissingProductionComposer(): void
    {
        $this->writeProductionManifest($this->projectDir . '/missing-production-composer');
        putenv('PATH=');
        putenv('WPM_COMPOSER');

        $this->expectComposerUnavailable();
    }

    private function writeScript(string $path, string $marker): void
    {
        file_put_contents($path, "#!/bin/sh\necho " . $marker . "\n");
        chmod($path, 0755);
    }

    private function writeProductionManifest(string $composerPath): void
    {
        file_put_contents($this->projectDir . '/wpackage.json', json_encode([
            'production' => ['composer' => $composerPath],
            'core' => '*',
            'plugins' => (object) [],
            'themes' => (object) [],
        ], JSON_THROW_ON_ERROR));
    }

    private function runComposer(int $verbosity = OutputInterface::VERBOSITY_VERY_VERBOSE): string
    {
        $output = new BufferedOutput($verbosity);
        (new Composer($this->projectDir))->run([], $output);

        return $output->fetch();
    }

    private function expectComposerUnavailable(): void
    {
        try {
            (new Composer($this->projectDir))->run([], new BufferedOutput());
            self::fail('Expected Composer to be unavailable.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be found or is not executable', $exception->getMessage());
            self::assertStringContainsString('WPM_COMPOSER', $exception->getMessage());
            self::assertStringContainsString('aliases are not available', $exception->getMessage());
        }
    }

    private function restoreEnvironment(string $name, string|false $value): void
    {
        if ($value === false) {
            putenv($name);

            return;
        }

        putenv($name . '=' . $value);
    }
}