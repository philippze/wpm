<?php

declare(strict_types=1);

namespace Wpm\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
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

        foreach (new \FilesystemIterator($this->projectDir) as $entry) {
            unlink($entry->getPathname());
        }
        rmdir($this->projectDir);
    }

    public function testReportsMissingConfiguredComposerPath(): void
    {
        putenv('WPM_COMPOSER=' . $this->projectDir . '/missing-composer');

        $this->expectComposerUnavailable();
    }

    public function testReportsNonExecutableConfiguredComposerPath(): void
    {
        $path = $this->projectDir . '/composer';
        file_put_contents($path, "#!/bin/sh\nexit 0\n");
        chmod($path, 0644);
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