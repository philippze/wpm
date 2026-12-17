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
        self::assertStringContainsString('import', $tester->getDisplay());
        self::assertStringContainsString('install', $tester->getDisplay());
        self::assertStringContainsString('uninstall', $tester->getDisplay());
        self::assertStringContainsString('update', $tester->getDisplay());
        self::assertStringContainsString('wp', $tester->getDisplay());
    }

    public function testHelpWithoutCommandShowsProjectOverview(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'help'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('WordPress Package Manager', $tester->getDisplay());
        self::assertStringContainsString('install plugin|theme <name>[@<constraint>]', $tester->getDisplay());
        self::assertStringContainsString('import plugin|theme <name>', $tester->getDisplay());
        self::assertStringContainsString('wpackage-lock.json', $tester->getDisplay());
        self::assertStringContainsString('wpm wp plugin list', $tester->getDisplay());
        self::assertStringContainsString('does not activate plugins or themes', $tester->getDisplay());
        self::assertStringContainsString('local ZIP archives', $tester->getDisplay());
        self::assertStringContainsString('premium-plugin.zip', $tester->getDisplay());
        self::assertStringContainsString('Environment:', $tester->getDisplay());
        self::assertStringContainsString('WPM_COMPOSER', $tester->getDisplay());
        self::assertStringContainsString('WPM_SSH', $tester->getDisplay());
        self::assertStringContainsString('production.ssh', $tester->getDisplay());
        self::assertStringContainsString('shell aliases are not available', $tester->getDisplay());
        self::assertStringContainsString('production.composer', $tester->getDisplay());
        self::assertStringContainsString('Restore web/ from composer.lock and wpackage-lock.json', $tester->getDisplay());
    }

    public function testRunningWithoutCommandShowsProjectOverview(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run([], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('WordPress Package Manager', $tester->getDisplay());
        self::assertStringContainsString('Available commands:', $tester->getDisplay());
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
        self::assertStringContainsString('Installs WordPress core, plugins, and themes using Composer.', $tester->getDisplay());
        self::assertStringContainsString('web/', $tester->getDisplay());
        self::assertStringContainsString('wpm install core [<constraint>]', $tester->getDisplay());
        self::assertStringContainsString('A bare `wpm install` restores the state', $tester->getDisplay());
        self::assertStringContainsString('Examples:', $tester->getDisplay());
        self::assertStringContainsString('wpm install plugin akismet@^5.3', $tester->getDisplay());
        self::assertStringContainsString('wpm install plugin ./downloads/premium-plugin.zip', $tester->getDisplay());
    }

    public function testHelpShowsWpCliUsage(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'help', 'command_name' => 'wp'],
            ['decorated' => false]
        );

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('wpm wp <wp-cli arguments...>', $tester->getDisplay());
        self::assertStringContainsString('--path=web by default', $tester->getDisplay());
        self::assertStringContainsString('Place wp-cli.yml in the project directory', $tester->getDisplay());
    }

    public function testCommandListIncludesUninstallDescription(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'list'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Remove wpm-managed plugins or themes (not yet implemented).', $tester->getDisplay());
    }

    public function testVersionOptionShowsApplicationVersion(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(['--version' => true], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString(Application::VERSION, $tester->getDisplay());
    }

    public function testUninstallCommandReturnsFailureAndExplainsWhy(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'uninstall', 'type' => 'plugin', 'names' => ['akismet']], ['decorated' => false]);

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