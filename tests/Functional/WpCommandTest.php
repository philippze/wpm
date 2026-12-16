<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Wpm\Application;
use Wpm\Command\WpCommand;

final class WpCommandTest extends TestCase
{
    private string $projectDir;
    private string $wpLog;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-wp-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir);
        mkdir($this->projectDir . '/vendor/bin', 0777, true);
        $this->wpLog = $this->projectDir . '/wp.log';
        file_put_contents($this->projectDir . '/composer.json', "{\n    \"config\": {\"vendor-dir\": \"vendor\"}\n}\n");
        file_put_contents($this->projectDir . '/vendor/bin/wp', <<<'PHP'
            #!/usr/bin/env php
            <?php
            file_put_contents(getenv('WPM_FAKE_WP_LOG'), json_encode([
                'cwd' => getcwd(),
                'args' => array_slice($argv, 1),
            ], JSON_THROW_ON_ERROR));
            echo "wp stdout\n";
            fwrite(STDERR, "wp stderr\n");
            exit((int) (getenv('WPM_FAKE_WP_EXIT') ?: 0));
            PHP
        );
        chmod($this->projectDir . '/vendor/bin/wp', 0755);
        $this->setEnvironment('WPM_FAKE_WP_LOG', $this->wpLog);
        $this->setEnvironment('WPM_FAKE_WP_EXIT', '0');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
        foreach ($this->originalEnvironment as $name => $value) {
            if ($value === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv($name . '=' . $value);
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }
    }

    public function testPassesRawArgumentsAddsDefaultPathAndRunsFromProjectDirectory(): void
    {
        $output = new BufferedOutput();
        $application = new Application($this->projectDir);
        $status = $application->doRun(
            new ArgvInput(['bin/wpm', 'wp', '--format=json', '--help', '--version', 'plugin', 'list']),
            $output
        );
        $display = $output->fetch();

        self::assertSame(0, $status, $display);
        self::assertSame([
            'cwd' => $this->projectDir,
            'args' => ['--path=web', '--format=json', '--help', '--version', 'plugin', 'list'],
        ], json_decode((string) file_get_contents($this->wpLog), true, 512, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('wp stdout', $display);
    }

    public function testDoesNotOverrideExplicitPath(): void
    {
        $output = new BufferedOutput();
        $application = new Application($this->projectDir);
        $status = $application->doRun(
            new ArgvInput(['bin/wpm', 'wp', '--path=custom-wordpress', 'plugin', 'list']),
            $output
        );

        self::assertSame(0, $status);
        self::assertSame(
            ['--path=custom-wordpress', 'plugin', 'list'],
            json_decode((string) file_get_contents($this->wpLog), true, 512, JSON_THROW_ON_ERROR)['args']
        );
    }

    public function testPreservesWpCliExitCode(): void
    {
        $this->setEnvironment('WPM_FAKE_WP_EXIT', '7');
        $application = new Application($this->projectDir);

        $status = $application->doRun(
            new ArgvInput(['bin/wpm', 'wp', 'plugin', 'list']),
            new BufferedOutput()
        );

        self::assertSame(7, $status);
    }

    public function testReportsMissingWpCli(): void
    {
        unlink($this->projectDir . '/vendor/bin/wp');
        $application = new Application($this->projectDir);
        $output = new BufferedOutput();

        $status = $application->doRun(
            new ArgvInput(['bin/wpm', 'wp', 'plugin', 'list']),
            $output
        );
        $display = $output->fetch();

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('wp-cli was not found or is not executable', $display);
        self::assertStringContainsString('composer require wp-cli/wp-cli-bundle', $display);
    }

    public function testArrayInputPassesArgumentsThrough(): void
    {
        $tester = new CommandTester(new WpCommand($this->projectDir));
        $status = $tester->execute(['args' => ['plugin', 'list']], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertSame(
            ['--path=web', 'plugin', 'list'],
            json_decode((string) file_get_contents($this->wpLog), true, 512, JSON_THROW_ON_ERROR)['args']
        );
        self::assertStringContainsString('wp stdout', $tester->getDisplay());
    }

    public function testApplicationTesterCanInvokeWpCommand(): void
    {
        $application = new Application($this->projectDir);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        $status = $tester->run(
            ['command' => 'wp', 'args' => ['plugin', 'list']],
            ['decorated' => false]
        );

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertSame(
            ['--path=web', 'plugin', 'list'],
            json_decode((string) file_get_contents($this->wpLog), true, 512, JSON_THROW_ON_ERROR)['args']
        );
    }

    public function testCliEntrypointPassesWpCliHelpAndVersionOptionsThrough(): void
    {
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__, 2) . '/bin/wpm',
            'wp',
            '--help',
            '--version',
        ], $this->projectDir);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('wp stdout', $process->getOutput());
        self::assertStringContainsString('wp stderr', $process->getErrorOutput());
        self::assertSame(
            ['--path=web', '--help', '--version'],
            json_decode((string) file_get_contents($this->wpLog), true, 512, JSON_THROW_ON_ERROR)['args']
        );
    }

    private function setEnvironment(string $name, string $value): void
    {
        if (!array_key_exists($name, $this->originalEnvironment)) {
            $this->originalEnvironment[$name] = getenv($name);
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}