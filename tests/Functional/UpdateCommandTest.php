<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Application;

final class UpdateCommandTest extends TestCase
{
    private string $projectDir;
    private string $composerLog;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-update-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir);
        $this->composerLog = $this->projectDir . '/composer.log';

        $this->setEnvironment('WPM_COMPOSER', dirname(__DIR__) . '/Fixtures/bin/composer');
        $this->setEnvironment('WPM_FAKE_COMPOSER_LOG', $this->composerLog);
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '0');
        $this->setEnvironment('WPM_FAKE_WP_VERSION', '6.9.1');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '1.0.0');
        $this->setEnvironment('WPM_FAKE_MISSING_PACKAGES', '');
        $this->setEnvironment('WPM_FAKE_UNAVAILABLE_VERSIONS', '');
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

    public function testUpdatesCoreWithinManifestConstraintAndKeepsManifestUnchanged(): void
    {
        $this->writeManifest();
        $this->runCommand(['command' => 'install', 'type' => 'core']);
        $manifestBefore = file_get_contents($this->projectDir . '/wpackage.json');
        $this->setEnvironment('WPM_FAKE_WP_VERSION', '6.9.2');

        $tester = $this->runCommand(['command' => 'update', 'type' => 'core']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame($manifestBefore, file_get_contents($this->projectDir . '/wpackage.json'));
        self::assertSame('6.9.2', json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'))->core->version);
        self::assertStringContainsString('Updated WordPress core to 6.9.2.', $tester->getDisplay());
        self::assertStringContainsString('update-db', $tester->getDisplay());
        self::assertContains(
            ['update', 'roots/wordpress-no-content', '--no-interaction', '--no-progress'],
            $this->composerCommands()
        );
    }

    public function testCoreUpdateDoesNotCopyFilesWhenAlreadyUpToDate(): void
    {
        $this->writeManifest();
        $this->runCommand(['command' => 'install', 'type' => 'core']);
        file_put_contents($this->projectDir . '/web/index.php', 'local core file');

        $tester = $this->runCommand(
            ['command' => 'update', 'type' => 'core'],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('local core file', file_get_contents($this->projectDir . '/web/index.php'));
        self::assertStringContainsString('already up to date (6.9.1)', $tester->getDisplay());
        self::assertStringNotContainsString('update-db', $tester->getDisplay());
    }

    public function testCoreUpdateRequiresCoreToBeInstalledFirst(): void
    {
        $this->writeManifest();

        $tester = $this->runCommand(['command' => 'update', 'type' => 'core']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Run wpm install core first', $tester->getDisplay());
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testUpdatesPluginAndDeletesFilesFromThePreviousVersion(): void
    {
        $this->writeManifest(['akismet' => '*']);
        $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']]);
        self::assertFileExists($this->projectDir . '/web/wp-content/plugins/akismet/obsolete.txt');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.0.0');

        $tester = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => ['akismet']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/web/wp-content/plugins/akismet/obsolete.txt');
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.0.0', $lock['plugins']['akismet']['version']);
        self::assertSame('assets for 2.0.0', file_get_contents($this->projectDir . '/web/wp-content/plugins/akismet/assets.txt'));
        self::assertContains(
            ['update', 'wp-plugin/akismet', '--no-interaction', '--no-progress'],
            $this->composerCommands()
        );
    }

    public function testUpdateRejectsPackagesNotManagedInTheLockFile(): void
    {
        $this->writeManifest(['akismet' => '*']);

        $tester = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => ['akismet']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('akismet is not managed by wpm', $tester->getDisplay());
        self::assertNotContains(['update', 'wp-plugin/akismet', '--no-interaction', '--no-progress'], $this->composerCommands());
        self::assertFileDoesNotExist($this->projectDir . '/composer.json');
    }

    public function testDeclinedOverwriteRestoresComposerFilesAndForceSynchronizesPackage(): void
    {
        $this->writeManifest(['akismet' => '*']);
        $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']]);
        $pluginDir = $this->projectDir . '/web/wp-content/plugins/akismet';
        file_put_contents($pluginDir . '/akismet.php', 'local modification');
        file_put_contents($pluginDir . '/custom.txt', 'local file');
        $composerJson = file_get_contents($this->projectDir . '/composer.json');
        $composerLock = file_get_contents($this->projectDir . '/composer.lock');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.0.0');

        $declined = $this->runCommand(
            ['command' => 'update', 'type' => 'plugin', 'names' => ['akismet']],
            ['decorated' => false, 'interactive' => false]
        );

        self::assertSame(Command::FAILURE, $declined->getStatusCode());
        self::assertStringContainsString('files in', $declined->getDisplay());
        self::assertStringContainsString('differ from installed version 1.0.0', $declined->getDisplay());
        self::assertStringContainsString("diff -r 'vendor/wp-plugin/akismet' 'web/wp-content/plugins/akismet'", $declined->getDisplay());
        self::assertStringContainsString('use --force to overwrite', $declined->getDisplay());
        self::assertSame('local modification', file_get_contents($pluginDir . '/akismet.php'));
        self::assertSame($composerJson, file_get_contents($this->projectDir . '/composer.json'));
        self::assertSame($composerLock, file_get_contents($this->projectDir . '/composer.lock'));

        $forced = $this->runCommand(
            ['command' => 'update', 'type' => 'plugin', 'names' => ['akismet'], '--force' => true],
            ['decorated' => false, 'interactive' => false]
        );

        self::assertSame(Command::SUCCESS, $forced->getStatusCode(), $forced->getDisplay());
        self::assertStringContainsString('Updated plugin akismet (2.0.0).', $forced->getDisplay());
        self::assertStringContainsString('Version: 2.0.0', file_get_contents($pluginDir . '/akismet.php'));
        self::assertFileDoesNotExist($pluginDir . '/custom.txt');
    }

    public function testUpdateWithoutArgumentsUpdatesCorePluginsAndThemes(): void
    {
        $this->writeManifest(['akismet' => '*'], ['my-theme' => '*']);
        $this->runCommand(['command' => 'install', 'type' => 'core']);
        $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']]);
        $this->runCommand(['command' => 'install', 'type' => 'theme', 'names' => ['my-theme']]);
        $this->setEnvironment('WPM_FAKE_WP_VERSION', '6.9.2');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.0.0');

        $tester = $this->runCommand(['command' => 'update']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('6.9.2', $lock['core']['version']);
        self::assertSame('2.0.0', $lock['plugins']['akismet']['version']);
        self::assertSame('2.0.0', $lock['themes']['my-theme']['version']);
        $commands = $this->composerCommands();
        self::assertContains(['update', 'roots/wordpress-no-content', '--no-interaction', '--no-progress'], $commands);
        self::assertContains(['update', 'wp-plugin/akismet', '--no-interaction', '--no-progress'], $commands);
        self::assertContains(['update', 'wp-theme/my-theme', '--no-interaction', '--no-progress'], $commands);
    }

    public function testUpdateAlignsComposerRequirementWithManifestConstraint(): void
    {
        $this->writeManifest(['akismet' => '^1.0']);
        $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']]);
        $composerJson = json_decode((string) file_get_contents($this->projectDir . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $composerJson['require']['wp-plugin/akismet'] = '*';
        file_put_contents(
            $this->projectDir . '/composer.json',
            json_encode($composerJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
        );
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.0.0');

        $tester = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => ['akismet']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $commands = $this->composerCommands();
        self::assertContains(['require', 'wp-plugin/akismet:^1.0', '--no-update', '--no-interaction'], $commands);
        self::assertContains(['update', 'wp-plugin/akismet', '--no-interaction', '--no-progress'], $commands);
        self::assertSame('^1.0', json_decode((string) file_get_contents($this->projectDir . '/composer.json'), true)['require']['wp-plugin/akismet']);
        self::assertSame('^1.0', json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true)['plugins']['akismet']);
    }

    private function writeManifest(array $plugins = [], array $themes = []): void
    {
        file_put_contents(
            $this->projectDir . '/wpackage.json',
            json_encode([
                'core' => '^6.9',
                'plugins' => $plugins === [] ? new \stdClass() : $plugins,
                'themes' => $themes === [] ? new \stdClass() : $themes,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
        );
    }

    private function runCommand(array $arguments, array $options = []): ApplicationTester
    {
        $application = new Application($this->projectDir);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run($arguments, $options + ['decorated' => false]);

        return $tester;
    }

    private function composerCommands(): array
    {
        if (!is_file($this->composerLog)) {
            return [];
        }

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file($this->composerLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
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