<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Application;

final class InstallCoreCommandTest extends TestCase
{
    private string $projectDir;
    private string $composerLog;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-install-core-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir);
        $this->composerLog = $this->projectDir . '/composer.log';

        $this->setEnvironment('WPM_COMPOSER', dirname(__DIR__) . '/Fixtures/bin/composer');
        $this->setEnvironment('WPM_FAKE_COMPOSER_LOG', $this->composerLog);
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '0');
        $this->setEnvironment('WPM_FAKE_WP_VERSION', '6.9.1');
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

    public function testRequiresCoreAndCopiesFilesWithoutTouchingSiteSpecificFiles(): void
    {
        $this->writeManifest('*');
        mkdir($this->projectDir . '/web/wp-content/uploads', 0777, true);
        file_put_contents($this->projectDir . '/web/wp-config.php', "<?php // local config\n");
        file_put_contents($this->projectDir . '/web/.htaccess', "# local rules\n");
        file_put_contents($this->projectDir . '/web/wp-content/uploads/keep.txt', 'keep');
        file_put_contents($this->projectDir . '/web/index.php', 'old core file');
        file_put_contents($this->projectDir . '/web/custom.txt', 'custom');

        $tester = $this->createApplicationTester();
        $status = $tester->run(['command' => 'install', 'type' => 'core'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertSame("<?php // Fake WordPress core\n", file_get_contents($this->projectDir . '/web/index.php'));
        self::assertFileExists($this->projectDir . '/web/wp-admin/admin.php');
        self::assertFileExists($this->projectDir . '/web/wp-includes/version.php');
        self::assertSame("*\n", file_get_contents($this->projectDir . '/web/wp-admin/.gitignore'));
        self::assertSame("*\n", file_get_contents($this->projectDir . '/web/wp-includes/.gitignore'));
        self::assertSame("<?php // local config\n", file_get_contents($this->projectDir . '/web/wp-config.php'));
        self::assertSame("# local rules\n", file_get_contents($this->projectDir . '/web/.htaccess'));
        self::assertSame('keep', file_get_contents($this->projectDir . '/web/wp-content/uploads/keep.txt'));
        self::assertSame('custom', file_get_contents($this->projectDir . '/web/custom.txt'));
        self::assertFileExists($this->projectDir . '/web/wp-content');
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'));
        self::assertSame('roots/wordpress-no-content', $lock->core->package);
        self::assertSame('6.9.1', $lock->core->version);
        self::assertSame([], (array) $lock->plugins);
        self::assertSame([], (array) $lock->themes);
        $composerJson = json_decode((string) file_get_contents($this->projectDir . '/composer.json'), true);
        self::assertSame('*', $composerJson['require']['roots/wordpress-no-content']);
        $commands = array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file($this->composerLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
        );
        self::assertSame('require', $commands[0][0]);
        self::assertSame('roots/wordpress-no-content:*', $commands[0][1]);
    }

    public function testCreatesClassicWordPressDirectoriesOnFirstInstall(): void
    {
        $this->writeManifest('*');
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'install', 'type' => 'core'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertDirectoryExists($this->projectDir . '/web/wp-admin');
        self::assertDirectoryExists($this->projectDir . '/web/wp-includes');
        self::assertDirectoryExists($this->projectDir . '/web/wp-content');
        self::assertFileDoesNotExist($this->projectDir . '/web/wp-config.php');
        self::assertFileDoesNotExist($this->projectDir . '/web/.maintenance');
    }

    public function testUpdateDeletesStaleFilesAndUsesExistingComposerRequirement(): void
    {
        $this->writeManifest('^6.9');
        $firstInstall = $this->createApplicationTester();
        self::assertSame(
            Command::SUCCESS,
            $firstInstall->run(['command' => 'install', 'type' => 'core'], ['decorated' => false]),
            $firstInstall->getDisplay()
        );

        file_put_contents($this->projectDir . '/web/wp-includes/stale.php', 'stale');
        file_put_contents($this->projectDir . '/web/old-root-file.php', 'old root');
        $this->setEnvironment('WPM_FAKE_WP_VERSION', '6.9.2');

        $tester = $this->createApplicationTester();
        $status = $tester->run(['command' => 'install', 'type' => 'core'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/web/wp-includes/stale.php');
        self::assertFileDoesNotExist($this->projectDir . '/web/.maintenance');
        self::assertSame('old root', file_get_contents($this->projectDir . '/web/old-root-file.php'));
        self::assertSame('6.9.2', json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'))->core->version);
        self::assertStringContainsString('update-db', $tester->getDisplay());

        $commands = array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file($this->composerLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
        );
        self::assertSame('require', $commands[0][0]);
        self::assertSame('install', $commands[1][0]);
    }

    public function testExplicitConstraintUpdatesManifest(): void
    {
        $this->writeManifest('^6.9');
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'install', 'type' => 'core', 'names' => ['~6.8.0']],
            ['decorated' => false]
        );

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertStringContainsString('"core": "~6.8.0"', file_get_contents($this->projectDir . '/wpackage.json'));
        $command = json_decode((string) file_get_contents($this->composerLog), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('roots/wordpress-no-content:~6.8.0', $command[1]);
    }

    public function testUsesConfiguredComposerVendorDirectory(): void
    {
        $this->writeManifest('*');
        file_put_contents(
            $this->projectDir . '/composer.json',
            json_encode(['config' => ['vendor-dir' => 'build/dependencies']], JSON_PRETTY_PRINT) . "\n"
        );
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'install', 'type' => 'core'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/build/dependencies/roots/wordpress-no-content/wp-includes/version.php');
        self::assertFileDoesNotExist($this->projectDir . '/vendor/roots/wordpress-no-content/wp-includes/version.php');
    }

    public function testRejectsInvalidConstraintBeforeRunningComposer(): void
    {
        $this->writeManifest('^6.9');
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'install', 'type' => 'core', 'names' => ['not-a-constraint']],
            ['decorated' => false]
        );

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('valid version constraint', $tester->getDisplay());
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testRequiresInitBeforeInstallingCore(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'install', 'type' => 'core'], ['decorated' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Run wpm init first', $tester->getDisplay());
    }

    public function testReportsComposerFailure(): void
    {
        $this->writeManifest('*');
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '1');
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'install', 'type' => 'core'], ['decorated' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Simulated Composer failure', $tester->getDisplay());
    }

    private function writeManifest(string $constraint): void
    {
        file_put_contents(
            $this->projectDir . '/wpackage.json',
            json_encode(['core' => $constraint, 'plugins' => new \stdClass(), 'themes' => new \stdClass()], JSON_PRETTY_PRINT) . "\n"
        );
    }

    private function createApplicationTester(): ApplicationTester
    {
        $application = new Application($this->projectDir);
        $application->setAutoExit(false);

        return new ApplicationTester($application);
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