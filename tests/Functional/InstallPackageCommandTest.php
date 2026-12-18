<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Application;

final class InstallPackageCommandTest extends TestCase
{
    private string $projectDir;
    private string $composerLog;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-install-package-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir);
        $this->composerLog = $this->projectDir . '/composer.log';

        $this->setEnvironment('WPM_COMPOSER', dirname(__DIR__) . '/Fixtures/bin/composer');
        $this->setEnvironment('WPM_FAKE_COMPOSER_LOG', $this->composerLog);
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '0');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.2.5');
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

    public function testInstallsPluginWithDefaultConstraintAndInstallerPaths(): void
    {
        $this->writeManifest();
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/vendor/wp-plugin/akismet/akismet.php');
        self::assertFileExists($this->projectDir . '/web/wp-content/plugins/akismet/akismet.php');
        self::assertSame("*\n", file_get_contents($this->projectDir . '/web/wp-content/plugins/akismet/.gitignore'));

        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('*', $manifest['plugins']['akismet']);
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('wp-plugin/akismet', $lock['plugins']['akismet']['package']);
        self::assertSame('2.2.5', $lock['plugins']['akismet']['version']);
        self::assertStringStartsWith('sha256:', $lock['plugins']['akismet']['hash']);
        self::assertArrayNotHasKey('checksums', $lock['plugins']['akismet']);

        $composerJson = json_decode((string) file_get_contents($this->projectDir . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('*', $composerJson['require']['wp-plugin/akismet']);
        self::assertSame(
            ['type' => 'composer', 'url' => 'https://repo.wp-packages.org'],
            $composerJson['repositories']['wp-packages']
        );
        self::assertTrue($composerJson['config']['allow-plugins']['composer/installers']);
        self::assertSame(
            ['type:wordpress-plugin'],
            $composerJson['extra']['installer-paths']['vendor/wp-plugin/{$name}/']
        );
        self::assertSame(
            ['type:wordpress-theme'],
            $composerJson['extra']['installer-paths']['vendor/wp-theme/{$name}/']
        );
    }

    public function testPreservesProductionConfigurationWhenInstallingPlugin(): void
    {
        file_put_contents(
            $this->projectDir . '/wpackage.json',
            "{\n    \"production\": {\n        \"siteurl\": \"https://www.example.com\",\n        \"ssh\": \"deploy@example.com:/var/www/site\",\n        \"composer\": \"/home/www/bin/composer\"\n    },\n    \"core\": \"*\",\n    \"plugins\": {},\n    \"themes\": {}\n}\n"
        );
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://www.example.com', $manifest['production']['siteurl']);
        self::assertSame('deploy@example.com:/var/www/site', $manifest['production']['ssh']);
        self::assertSame('/home/www/bin/composer', $manifest['production']['composer']);
        self::assertArrayHasKey('akismet', $manifest['plugins']);
    }

    public function testInstallsThemeWithRequestedConstraintIntoThemesDirectory(): void
    {
        $this->writeManifest();
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'install', 'type' => 'theme', 'names' => ['my-theme@^1.2']],
            ['decorated' => false]
        );

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/web/wp-content/themes/my-theme/style.css');
        self::assertFileExists($this->projectDir . '/web/wp-content/themes/my-theme/index.php');
        self::assertFileDoesNotExist($this->projectDir . '/web/wp-content/plugins/my-theme/style.css');
        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('^1.2', $manifest['themes']['my-theme']);
        $composerJson = json_decode((string) file_get_contents($this->projectDir . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('^1.2', $composerJson['require']['wp-theme/my-theme']);
    }

    public function testRespectsAConfiguredProjectRelativeVendorDirectory(): void
    {
        $this->writeManifest();
        file_put_contents(
            $this->projectDir . '/composer.json',
            "{\n    \"config\": {\n        \"vendor-dir\": \"packages\"\n    }\n}\n"
        );
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/packages/wp-plugin/akismet/akismet.php');
        $composerJson = json_decode((string) file_get_contents($this->projectDir . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            ['type:wordpress-plugin'],
            $composerJson['extra']['installer-paths']['packages/wp-plugin/{$name}/']
        );
    }

    public function testAdoptsAnIdenticalExistingPluginAtItsDetectedVersion(): void
    {
        $this->writeManifest();
        $pluginDir = $this->projectDir . '/web/wp-content/plugins/akismet';
        mkdir($pluginDir, 0777, true);
        file_put_contents($pluginDir . '/akismet.php', "<?php\n/*\nPlugin Name: Fake akismet\nVersion: 1.0.0\n*/\n");
        file_put_contents($pluginDir . '/assets.txt', 'assets for 1.0.0');
        file_put_contents($pluginDir . '/obsolete.txt', 'obsolete');

        $tester = $this->createApplicationTester();
        $status = $tester->run(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertStringContainsString('Adopted plugin akismet (1.0.0).', $tester->getDisplay());
        self::assertSame('assets for 1.0.0', file_get_contents($pluginDir . '/assets.txt'));
        self::assertSame("*\n", file_get_contents($pluginDir . '/.gitignore'));
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1.0.0', $lock['plugins']['akismet']['version']);

        $commands = $this->composerCommands();
        self::assertContains(['require', 'wp-plugin/akismet:*', '--no-update', '--no-interaction'], $commands);
        self::assertContains(
            ['update', 'wp-plugin/akismet', '--with', 'wp-plugin/akismet:1.0.0', '--no-interaction', '--no-progress'],
            $commands
        );
    }

    public function testWarnsAndPreservesAnUnmanagedPluginWithDifferentFiles(): void
    {
        $this->writeManifest();
        $pluginDir = $this->projectDir . '/web/wp-content/plugins/akismet';
        mkdir($pluginDir, 0777, true);
        file_put_contents($pluginDir . '/akismet.php', "<?php\n/*\nPlugin Name: Fake akismet\nVersion: 1.0.0\n*/\n");
        file_put_contents($pluginDir . '/assets.txt', 'custom assets');

        $tester = $this->createApplicationTester();
        $status = $tester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']],
            ['decorated' => false, 'interactive' => false]
        );

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('akismet: files in', $tester->getDisplay());
        self::assertStringContainsString('differ from installed version 1.0.0', $tester->getDisplay());
        self::assertStringContainsString("diff -r 'vendor/wp-plugin/akismet' 'web/wp-content/plugins/akismet'", $tester->getDisplay());
        self::assertStringNotContainsString('Modified:', $tester->getDisplay());
        self::assertSame('custom assets', file_get_contents($pluginDir . '/assets.txt'));
        $composerJson = json_decode((string) file_get_contents($this->projectDir . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('wp-plugin/akismet', $composerJson['require']);
        self::assertFileDoesNotExist($this->projectDir . '/wpackage-lock.json');
    }

    public function testNonInteractiveInstallDoesNotOverwriteChangedManagedFiles(): void
    {
        $this->writeManifest();
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '1.0.0');
        $firstInstall = $this->createApplicationTester();
        self::assertSame(
            Command::SUCCESS,
            $firstInstall->run(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']], ['decorated' => false]),
            $firstInstall->getDisplay()
        );

        $pluginDir = $this->projectDir . '/web/wp-content/plugins/akismet';
        file_put_contents($pluginDir . '/akismet.php', 'local modification');
        $composerJson = file_get_contents($this->projectDir . '/composer.json');
        $composerLock = file_get_contents($this->projectDir . '/composer.lock');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.0.0');
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']],
            ['decorated' => false, 'interactive' => false]
        );

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('files in', $tester->getDisplay());
        self::assertStringContainsString("diff -r 'vendor/wp-plugin/akismet' 'web/wp-content/plugins/akismet'", $tester->getDisplay());
        self::assertStringContainsString('use --force to overwrite', $tester->getDisplay());
        self::assertSame('local modification', file_get_contents($pluginDir . '/akismet.php'));
        self::assertSame($composerJson, file_get_contents($this->projectDir . '/composer.json'));
        self::assertSame($composerLock, file_get_contents($this->projectDir . '/composer.lock'));
    }

    public function testForceOverwritesChangesAndDeletesAdditionalFiles(): void
    {
        $this->writeManifest();
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '1.0.0');
        $firstInstall = $this->createApplicationTester();
        self::assertSame(
            Command::SUCCESS,
            $firstInstall->run(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']], ['decorated' => false]),
            $firstInstall->getDisplay()
        );

        $pluginDir = $this->projectDir . '/web/wp-content/plugins/akismet';
        file_put_contents($pluginDir . '/akismet.php', 'local modification');
        file_put_contents($pluginDir . '/custom-cache.txt', 'extra');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.0.0');
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['akismet'], '--force' => true],
            ['decorated' => false, 'interactive' => false]
        );

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertStringContainsString('files in', $tester->getDisplay());
        self::assertStringContainsString('Version: 2.0.0', file_get_contents($pluginDir . '/akismet.php'));
        self::assertFileDoesNotExist($pluginDir . '/obsolete.txt');
        self::assertFileDoesNotExist($pluginDir . '/custom-cache.txt');
        self::assertFileExists($pluginDir . '/.gitignore');
    }

    public function testInteractiveConfirmationCanApproveOverwrite(): void
    {
        $this->writeManifest();
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '1.0.0');
        $firstInstall = $this->createApplicationTester();
        self::assertSame(
            Command::SUCCESS,
            $firstInstall->run(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']], ['decorated' => false]),
            $firstInstall->getDisplay()
        );

        $pluginDir = $this->projectDir . '/web/wp-content/plugins/akismet';
        file_put_contents($pluginDir . '/akismet.php', 'local modification');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.0.0');
        $tester = $this->createApplicationTester();
        $tester->setInputs(['y']);

        $status = $tester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']],
            ['decorated' => false, 'interactive' => true]
        );

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertStringContainsString('Overwrite akismet? [y/N]', $tester->getDisplay());
        self::assertStringContainsString('Version: 2.0.0', file_get_contents($pluginDir . '/akismet.php'));
    }

    public function testFailedPackageDoesNotPreventFollowingPackagesFromInstalling(): void
    {
        $this->writeManifest();
        $this->setEnvironment('WPM_FAKE_MISSING_PACKAGES', 'wp-plugin/missing');
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['missing', 'akismet']],
            ['decorated' => false, 'interactive' => false]
        );

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('missing: Could not install wp-plugin/missing from WP Packages.', $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/web/wp-content/plugins/missing');
        self::assertFileExists($this->projectDir . '/web/wp-content/plugins/akismet/akismet.php');
        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('missing', $manifest['plugins']);
        self::assertArrayHasKey('akismet', $manifest['plugins']);
    }

    public function testRejectsInvalidNamesAndConstraints(): void
    {
        $this->writeManifest();
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['../outside', 'good@not-a-constraint']],
            ['decorated' => false, 'interactive' => false]
        );

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('not a valid plugin or theme directory name', $tester->getDisplay());
        self::assertStringContainsString('not a valid version constraint', $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/composer.json');
    }

    public function testImportsPluginDirectoryByPathWithoutCallingComposer(): void
    {
        $this->writeManifest();
        $directory = $this->projectDir . '/web/wp-content/plugins/local-plugin';
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/local-plugin.php', "<?php\n/*\nPlugin Name: Local Plugin\nVersion: 1.2.3\n*/\n");

        $tester = $this->createApplicationTester();
        $status = $tester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['./web/wp-content/plugins/local-plugin']],
            ['decorated' => false]
        );

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('files', $lock['plugins']['local-plugin']['source']);
        self::assertSame('1.2.3', $lock['plugins']['local-plugin']['version']);
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testInfersThemeTypeFromDirectoryPathWhenTypeIsOmitted(): void
    {
        $this->writeManifest();
        $directory = $this->projectDir . '/web/wp-content/themes/local-theme';
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/style.css', "/*\nTheme Name: Local Theme\nVersion: 2.3.4\n*/\n");

        $tester = $this->createApplicationTester();
        $status = $tester->run(
            ['command' => 'install', 'type' => './web/wp-content/themes/local-theme'],
            ['decorated' => false]
        );

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('files', $lock['themes']['local-theme']['source']);
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testRejectsDirectoryPathsOutsideWordPressContentAndMismatchedTypes(): void
    {
        $this->writeManifest();
        $outside = $this->projectDir . '/downloads/local-plugin';
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/local-plugin.php', "<?php\n/*\nPlugin Name: Local Plugin\nVersion: 1.0.0\n*/\n");
        $theme = $this->projectDir . '/web/wp-content/themes/local-theme';
        mkdir($theme, 0777, true);
        file_put_contents($theme . '/style.css', "/*\nTheme Name: Local Theme\nVersion: 1.0.0\n*/\n");
        $plugin = $this->projectDir . '/web/wp-content/plugins/local-plugin';
        mkdir($plugin, 0777, true);
        file_put_contents($plugin . '/local-plugin.php', "<?php\n/*\nPlugin Name: Local Plugin\nVersion: 1.0.0\n*/\n");
        symlink($plugin, $this->projectDir . '/web/wp-content/plugins/linked-plugin');

        $outsideTester = $this->createApplicationTester();
        $outsideStatus = $outsideTester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['./downloads/local-plugin']],
            ['decorated' => false]
        );
        $mismatchedTester = $this->createApplicationTester();
        $mismatchedStatus = $mismatchedTester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['./web/wp-content/themes/local-theme']],
            ['decorated' => false]
        );
        $symlinkTester = $this->createApplicationTester();
        $symlinkStatus = $symlinkTester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['./web/wp-content/plugins/linked-plugin']],
            ['decorated' => false]
        );

        self::assertSame(Command::FAILURE, $outsideStatus);
        self::assertStringContainsString('must be directly inside web/wp-content/plugins or web/wp-content/themes', $outsideTester->getDisplay());
        self::assertSame(Command::FAILURE, $mismatchedStatus);
        self::assertStringContainsString('does not match the requested package type', $mismatchedTester->getDisplay());
        self::assertSame(Command::FAILURE, $symlinkStatus);
        self::assertStringContainsString('symbolic link', $symlinkTester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/wpackage-lock.json');
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testComposerFailureForExistingDirectorySuggestsLocalInstallPath(): void
    {
        $this->writeManifest();
        $directory = $this->projectDir . '/web/wp-content/plugins/premium-plugin';
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/premium-plugin.php', "<?php\n/*\nPlugin Name: Premium Plugin\nVersion: 1.0.0\n*/\n");
        $this->setEnvironment('WPM_FAKE_MISSING_PACKAGES', 'wp-plugin/premium-plugin');

        $tester = $this->createApplicationTester();
        $status = $tester->run(
            ['command' => 'install', 'type' => 'plugin', 'names' => ['premium-plugin']],
            ['decorated' => false]
        );

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('wpm install plugin ./web/wp-content/plugins/premium-plugin', $tester->getDisplay());
        self::assertFileExists($directory . '/premium-plugin.php');
    }

    private function writeManifest(): void
    {
        file_put_contents($this->projectDir . '/wpackage.json', "{\n    \"core\": \"*\",\n    \"plugins\": {},\n    \"themes\": {}\n}\n");
    }

    private function createApplicationTester(): ApplicationTester
    {
        $application = new Application($this->projectDir);
        $application->setAutoExit(false);

        return new ApplicationTester($application);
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