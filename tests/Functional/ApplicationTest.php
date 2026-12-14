<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Wpm\Application;

final class ApplicationTest extends TestCase
{
    public function testHelpListsWpmCommands(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'list'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('init', $tester->getDisplay());
        self::assertStringContainsString('install', $tester->getDisplay());
        self::assertStringContainsString('uninstall', $tester->getDisplay());
        self::assertStringContainsString('update', $tester->getDisplay());
    }

    public function testHelpShowsInstallUsageAndEnglishDescription(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'help', 'command_name' => 'install'],
            ['decorated' => false]
        );

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Usage:', $tester->getDisplay());
        self::assertStringContainsString('Installs packages from the wpackage.json manifest', $tester->getDisplay());
        self::assertStringContainsString('web/', $tester->getDisplay());
        self::assertStringContainsString('wpm install core [<constraint>]', $tester->getDisplay());
    }

    public function testVersionOptionShowsApplicationVersion(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(['--version' => true], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString(Application::VERSION, $tester->getDisplay());
    }

    public function testInstallCommandReturnsFailureAndExplainsWhy(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'install'], ['decorated' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('not yet implemented', $tester->getDisplay());
    }

    private function createApplicationTester(): ApplicationTester
    {
        $application = new Application();
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }
}