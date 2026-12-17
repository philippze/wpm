<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Application;

final class InstallAllCommandTest extends TestCase
{
    private string $projectDir;
    private string $composerLog;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-install-all-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir);
        $this->composerLog = $this->projectDir . '/composer.log';

        $this->setEnvironment('WPM_FAKE_COMPOSER_LOG', $this->composerLog);
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '0');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.2.5');
        $this->setEnvironment('WPM_FAKE_WP_VERSION', '6.9.1');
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

    public function testRestoresCoreAndComposerPackagesAfterClone(): void
    {
        $this->createInstalledProject();
        $manifest = file_get_contents($this->projectDir . '/wpackage.json');
        $lock = file_get_contents($this->projectDir . '/wpackage-lock.json');
        $filesystem = new Filesystem();
        $filesystem->remove([
            $this->projectDir . '/vendor',
            $this->projectDir . '/web/wp-admin',
            $this->projectDir . '/web/wp-includes',
            $this->projectDir . '/web/wp-content/plugins/akismet',
        ]);
        file_put_contents($this->composerLog, '');

        $tester = $this->runInstall();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/web/wp-includes/version.php');
        self::assertSame("*\n", file_get_contents($this->projectDir . '/web/wp-includes/.gitignore'));
        self::assertFileExists($this->projectDir . '/web/wp-content/plugins/akismet/akismet.php');
        self::assertSame("*\n", file_get_contents($this->projectDir . '/web/wp-content/plugins/akismet/.gitignore'));
        self::assertSame($manifest, file_get_contents($this->projectDir . '/wpackage.json'));
        self::assertSame($lock, file_get_contents($this->projectDir . '/wpackage-lock.json'));
        self::assertSame([['install', '--no-interaction', '--no-progress']], $this->composerCalls());
        self::assertStringContainsString('Installed WordPress core 6.9.1.', $tester->getDisplay());
        self::assertStringContainsString('Installed plugin akismet (2.2.5).', $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/web/.maintenance');
    }

    public function testReportsUpToDateWithoutCopying(): void
    {
        $this->createInstalledProject();
        file_put_contents($this->projectDir . '/web/wp-includes/marker.txt', 'untouched');

        $normalTester = $this->runInstall();

        self::assertSame(Command::SUCCESS, $normalTester->getStatusCode(), $normalTester->getDisplay());
        self::assertStringNotContainsString('WordPress core is up to date (6.9.1).', $normalTester->getDisplay());
        self::assertStringNotContainsString('Plugin akismet is up to date (2.2.5).', $normalTester->getDisplay());
        self::assertStringContainsString('Everything is up to date.', $normalTester->getDisplay());

        $verboseTester = $this->runInstall(false, OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(Command::SUCCESS, $verboseTester->getStatusCode(), $verboseTester->getDisplay());
        self::assertStringContainsString('WordPress core is up to date (6.9.1).', $verboseTester->getDisplay());
        self::assertStringContainsString('Plugin akismet is up to date (2.2.5).', $verboseTester->getDisplay());
        self::assertStringContainsString('Everything is up to date.', $verboseTester->getDisplay());
        self::assertFileExists($this->projectDir . '/web/wp-includes/marker.txt');
    }

    public function testCopiesNewVersionsAfterPullWithoutPrompting(): void
    {
        $this->createInstalledProject();
        $this->setLockedVersions('6.9.2', '3.0.0');
        $this->setEnvironment('WPM_FAKE_WP_VERSION', '6.9.2');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '3.0.0');

        $tester = $this->runInstall(false);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString("'6.9.2'", (string) file_get_contents($this->projectDir . '/web/wp-includes/version.php'));
        self::assertStringContainsString('Version: 3.0.0', (string) file_get_contents($this->projectDir . '/web/wp-content/plugins/akismet/akismet.php'));
        self::assertStringContainsString('wpm wp core update-db', $tester->getDisplay());
        self::assertStringNotContainsString('Overwrite', $tester->getDisplay());
    }

    public function testAsksBeforeOverwritingLocalChangesOfSameVersion(): void
    {
        $this->createInstalledProject();
        $pluginFile = $this->projectDir . '/web/wp-content/plugins/akismet/assets.txt';
        file_put_contents($pluginFile, 'changed by hand');

        $declined = $this->runInstall(false);

        self::assertSame(Command::FAILURE, $declined->getStatusCode(), $declined->getDisplay());
        self::assertStringContainsString('differ from installed version 2.2.5', $declined->getDisplay());
        self::assertSame('changed by hand', file_get_contents($pluginFile));

        $interactive = $this->createApplicationTester();
        $interactive->setInputs(['y']);
        $interactive->run(['command' => 'install'], ['decorated' => false, 'interactive' => true]);

        self::assertSame(Command::SUCCESS, $interactive->getStatusCode(), $interactive->getDisplay());
        self::assertStringContainsString('Overwrite akismet?', $interactive->getDisplay());
        self::assertSame('assets for 2.2.5', file_get_contents($pluginFile));
    }

    public function testForceOverwritesLocalChanges(): void
    {
        $this->createInstalledProject();
        $pluginFile = $this->projectDir . '/web/wp-content/plugins/akismet/assets.txt';
        file_put_contents($pluginFile, 'changed by hand');

        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'install', '--force' => true], ['decorated' => false, 'interactive' => false]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('assets for 2.2.5', file_get_contents($pluginFile));
    }

    public function testRejectsVendorVersionThatDiffersFromLock(): void
    {
        $this->createInstalledProject();
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '9.9.9');

        $tester = $this->runInstall();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Composer installed version 9.9.9, but wpackage-lock.json expects 2.2.5', $tester->getDisplay());
        self::assertStringContainsString('Version: 2.2.5', (string) file_get_contents($this->projectDir . '/web/wp-content/plugins/akismet/akismet.php'));
    }

    public function testChecksFileManagedPackagesAndReportsMissingOnes(): void
    {
        $this->createInstalledProject();
        $pluginDir = $this->projectDir . '/web/wp-content/plugins/custom-plugin';
        mkdir($pluginDir, 0777, true);
        file_put_contents($pluginDir . '/custom-plugin.php', "<?php\n/*\nPlugin Name: Custom\nVersion: 1.0.0\n*/\n");
        $import = $this->createApplicationTester();
        $import->run(['command' => 'import', 'type' => 'plugin', 'names' => ['custom-plugin']], ['decorated' => false]);
        self::assertSame(Command::SUCCESS, $import->getStatusCode(), $import->getDisplay());

        file_put_contents($pluginDir . '/extra.txt', 'local');
        $changed = $this->runInstall();
        self::assertSame(Command::SUCCESS, $changed->getStatusCode(), $changed->getDisplay());
        self::assertStringContainsString('custom-plugin: file-managed package differs', $changed->getDisplay());
        self::assertFileExists($pluginDir . '/extra.txt');

        (new Filesystem())->remove($pluginDir);
        $missing = $this->runInstall();
        self::assertSame(Command::FAILURE, $missing->getStatusCode(), $missing->getDisplay());
        self::assertStringContainsString('Restore it from Git', $missing->getDisplay());
    }

    public function testReportsManifestPackagesMissingFromLock(): void
    {
        $this->createInstalledProject();
        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        $manifest['plugins']['forgotten'] = '*';
        file_put_contents($this->projectDir . '/wpackage.json', json_encode($manifest, JSON_THROW_ON_ERROR));

        $tester = $this->runInstall();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Run `wpm install plugin forgotten` locally', $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/web/wp-content/plugins/akismet/akismet.php');
    }

    public function testRequiresManifest(): void
    {
        $tester = $this->runInstall();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Run wpm init first', $tester->getDisplay());
    }

    public function testStopsBeforeCopyingWhenComposerFails(): void
    {
        $this->createInstalledProject();
        (new Filesystem())->remove($this->projectDir . '/web/wp-includes');
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '1');

        $tester = $this->runInstall();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No files were copied', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->projectDir . '/web/wp-includes');
    }

    private function createInstalledProject(): void
    {
        file_put_contents($this->projectDir . '/wpackage.json', "{\n    \"core\": \"*\",\n    \"plugins\": {},\n    \"themes\": {}\n}\n");
        $core = $this->createApplicationTester();
        $core->run(['command' => 'install', 'type' => 'core'], ['decorated' => false]);
        self::assertSame(Command::SUCCESS, $core->getStatusCode(), $core->getDisplay());
        $plugin = $this->createApplicationTester();
        $plugin->run(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']], ['decorated' => false]);
        self::assertSame(Command::SUCCESS, $plugin->getStatusCode(), $plugin->getDisplay());
    }

    private function setLockedVersions(string $coreVersion, string $pluginVersion): void
    {
        $path = $this->projectDir . '/wpackage-lock.json';
        $lock = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $lock['core']['version'] = $coreVersion;
        $lock['plugins']['akismet']['version'] = $pluginVersion;
        file_put_contents($path, json_encode($lock, JSON_THROW_ON_ERROR));
    }

    private function runInstall(bool $interactive = false, int $verbosity = OutputInterface::VERBOSITY_NORMAL): ApplicationTester
    {
        $tester = $this->createApplicationTester();
        $tester->run(['command' => 'install'], ['decorated' => false, 'interactive' => $interactive, 'verbosity' => $verbosity]);

        return $tester;
    }

    private function composerCalls(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->composerLog)));

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_values($lines)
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
