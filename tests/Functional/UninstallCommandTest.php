<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Application;
use Wpm\Infrastructure\FileChecksums;
use Wpm\Lock\LockFile;

final class UninstallCommandTest extends TestCase
{
    private string $projectDir;
    private string $composerLog;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-uninstall-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir);
        $this->composerLog = $this->projectDir . '/composer.log';

        $this->setEnvironment('WPM_COMPOSER', dirname(__DIR__) . '/Fixtures/bin/composer');
        $this->setEnvironment('WPM_FAKE_COMPOSER_LOG', $this->composerLog);
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '0');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.2.5');
        $this->setEnvironment('WPM_FAKE_WP_OUTPUT', '[]');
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

    public function testRemovesComposerPackageAndRecordsLockTombstone(): void
    {
        $this->installPackage('plugin', 'akismet');
        $tester = $this->runCommand(['command' => 'uninstall', 'type' => 'plugin', 'names' => ['akismet']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Uninstalled plugin akismet.', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->projectDir . '/web/wp-content/plugins/akismet');
        self::assertDirectoryDoesNotExist($this->projectDir . '/vendor/wp-plugin/akismet');

        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('akismet', $manifest['plugins']);
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('akismet', $lock['plugins']);
        self::assertSame('composer', $lock['removed']['plugins']['akismet']['source']);
        self::assertSame('wp-plugin/akismet', $lock['removed']['plugins']['akismet']['package']);
        self::assertSame('2.2.5', $lock['removed']['plugins']['akismet']['version']);

        $composerJson = json_decode((string) file_get_contents($this->projectDir . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('wp-plugin/akismet', $composerJson['require']);
        $this->assertComposerCommandExists('remove', 'wp-plugin/akismet');
    }

    public function testRemovesFilesManagedPackageAndPrintsGitHint(): void
    {
        $this->writeManifest(['local-plugin' => '*']);
        $directory = $this->projectDir . '/web/wp-content/plugins/local-plugin';
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/local-plugin.php', "<?php\n");
        (new LockFile($this->projectDir))->updatePackage('plugins', 'local-plugin', [
            'source' => 'files',
            'version' => '1.0.0',
            'hash' => (new FileChecksums())->hash($directory),
        ]);

        $tester = $this->runCommand(['command' => 'uninstall', 'type' => 'plugin', 'names' => ['local-plugin']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertDirectoryDoesNotExist($directory);
        self::assertStringContainsString('Commit the deletion of web/wp-content/plugins/local-plugin in Git.', $tester->getDisplay());
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testRejectsUnmanagedPackageWithoutChangingFiles(): void
    {
        $this->writeManifest();
        $directory = $this->projectDir . '/web/wp-content/plugins/unmanaged';
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/unmanaged.php', 'keep');

        $tester = $this->runCommand(['command' => 'uninstall', 'type' => 'plugin', 'names' => ['unmanaged']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('unmanaged is not managed by wpm', $tester->getDisplay());
        self::assertFileExists($directory . '/unmanaged.php');
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testChangedFilesRequireConfirmationAndForceCanRemoveThem(): void
    {
        $this->installPackage('plugin', 'akismet');
        $directory = $this->projectDir . '/web/wp-content/plugins/akismet';
        file_put_contents($directory . '/local-change.txt', 'local change');
        $composerJson = file_get_contents($this->projectDir . '/composer.json');
        $composerLock = file_get_contents($this->projectDir . '/composer.lock');

        $declined = $this->runCommand(
            ['command' => 'uninstall', 'type' => 'plugin', 'names' => ['akismet']],
            ['interactive' => true, 'inputs' => ['n']]
        );

        self::assertSame(Command::FAILURE, $declined->getStatusCode());
        self::assertStringContainsString('Uninstall declined', $declined->getDisplay());
        self::assertFileExists($directory . '/local-change.txt');
        self::assertSame($composerJson, file_get_contents($this->projectDir . '/composer.json'));
        self::assertSame($composerLock, file_get_contents($this->projectDir . '/composer.lock'));

        $forced = $this->runCommand(
            ['command' => 'uninstall', 'type' => 'plugin', 'names' => ['akismet'], '--force' => true]
        );

        self::assertSame(Command::SUCCESS, $forced->getStatusCode(), $forced->getDisplay());
        self::assertDirectoryDoesNotExist($directory);
        $this->assertComposerCommandExists('remove', 'wp-plugin/akismet');
    }

    public function testActivePluginRequiresConfirmation(): void
    {
        $this->installPackage('plugin', 'akismet');
        $this->writeFakeWpCli();
        $this->setEnvironment('WPM_FAKE_WP_OUTPUT', '[{"name":"akismet","status":"active"}]');

        $tester = $this->runCommand(
            ['command' => 'uninstall', 'type' => 'plugin', 'names' => ['akismet']],
            ['interactive' => true, 'inputs' => ['n']]
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('akismet is active', $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/web/wp-content/plugins/akismet/akismet.php');
        $this->assertComposerCommandDoesNotExist('remove');
    }

    public function testActiveThemeRequiresForce(): void
    {
        $this->installPackage('theme', 'active-theme');
        $this->writeFakeWpCli();
        $this->setEnvironment('WPM_FAKE_WP_OUTPUT', '[{"name":"active-theme","status":"active"}]');

        $blocked = $this->runCommand(['command' => 'uninstall', 'type' => 'theme', 'names' => ['active-theme']]);

        self::assertSame(Command::FAILURE, $blocked->getStatusCode());
        self::assertStringContainsString('active theme or its parent', $blocked->getDisplay());
        self::assertDirectoryExists($this->projectDir . '/web/wp-content/themes/active-theme');

        $forced = $this->runCommand(
            ['command' => 'uninstall', 'type' => 'theme', 'names' => ['active-theme'], '--force' => true]
        );

        self::assertSame(Command::SUCCESS, $forced->getStatusCode(), $forced->getDisplay());
        self::assertDirectoryDoesNotExist($this->projectDir . '/web/wp-content/themes/active-theme');
    }

    public function testMissingWpCliOnlySkipsActiveCheck(): void
    {
        $this->installPackage('plugin', 'akismet');

        $tester = $this->runCommand(['command' => 'uninstall', 'type' => 'plugin', 'names' => ['akismet']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('wp-cli or the WordPress database is unavailable', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->projectDir . '/web/wp-content/plugins/akismet');
    }

    public function testBareInstallRemovesUnchangedTombstonedDirectory(): void
    {
        $this->writeManifest();
        $this->installCore();
        $directory = $this->projectDir . '/web/wp-content/plugins/removed-plugin';
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/removed-plugin.php', 'same as locked');
        $hash = (new FileChecksums())->hash($directory);
        (new LockFile($this->projectDir))->removePackage('plugins', 'removed-plugin', [
            'source' => 'composer',
            'package' => 'wp-plugin/removed-plugin',
            'version' => '1.0.0',
            'hash' => $hash,
        ]);

        $tester = $this->runCommand(['command' => 'install']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Removed plugin removed-plugin.', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($directory);
    }

    public function testBareInstallPromptsForChangedTombstoneAndForceRemovesIt(): void
    {
        $this->writeManifest();
        $this->installCore();
        $directory = $this->projectDir . '/web/wp-content/plugins/removed-plugin';
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/removed-plugin.php', 'locked version');
        $hash = (new FileChecksums())->hash($directory);
        (new LockFile($this->projectDir))->removePackage('plugins', 'removed-plugin', [
            'source' => 'files',
            'hash' => $hash,
        ]);
        file_put_contents($directory . '/removed-plugin.php', 'edited on this machine');

        $blocked = $this->runCommand(['command' => 'install']);

        self::assertSame(Command::FAILURE, $blocked->getStatusCode());
        self::assertFileExists($directory . '/removed-plugin.php');
        self::assertStringContainsString('removed package files', $blocked->getDisplay());

        $forced = $this->runCommand(['command' => 'install', '--force' => true]);

        self::assertSame(Command::SUCCESS, $forced->getStatusCode(), $forced->getDisplay());
        self::assertDirectoryDoesNotExist($directory);
    }

    public function testInstallingPackageClearsItsRemovalTombstone(): void
    {
        $this->installPackage('plugin', 'akismet');
        $removed = $this->runCommand(['command' => 'uninstall', 'type' => 'plugin', 'names' => ['akismet']]);
        self::assertSame(Command::SUCCESS, $removed->getStatusCode(), $removed->getDisplay());

        $installed = $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']]);

        self::assertSame(Command::SUCCESS, $installed->getStatusCode(), $installed->getDisplay());
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('akismet', $lock['removed']['plugins'] ?? []);
        self::assertArrayHasKey('akismet', $lock['plugins']);
    }

    private function installPackage(string $type, string $name): void
    {
        $this->writeManifest();
        $tester = $this->runCommand(['command' => 'install', 'type' => $type, 'names' => [$name]]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    private function installCore(): void
    {
        $tester = $this->runCommand(['command' => 'install', 'type' => 'core']);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    private function writeManifest(array $plugins = [], array $themes = []): void
    {
        file_put_contents($this->projectDir . '/wpackage.json', json_encode([
            'core' => '*',
            'plugins' => $plugins === [] ? (object) [] : $plugins,
            'themes' => $themes === [] ? (object) [] : $themes,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    private function writeFakeWpCli(): void
    {
        $binary = $this->projectDir . '/vendor/bin/wp';
        mkdir(dirname($binary), 0777, true);
        file_put_contents($binary, "#!/usr/bin/env php\n<?php\necho getenv('WPM_FAKE_WP_OUTPUT') ?: '[]';\n");
        chmod($binary, 0755);
    }

    private function runCommand(array $input, array $options = []): ApplicationTester
    {
        $application = new Application($this->projectDir);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        if (isset($options['inputs'])) {
            $tester->setInputs($options['inputs']);
            unset($options['inputs']);
        }
        $tester->run($input, $options + ['interactive' => false, 'decorated' => false]);

        return $tester;
    }

    private function assertComposerCommandExists(string $command, string $package): void
    {
        foreach ($this->composerCommands() as $arguments) {
            if (($arguments[0] ?? null) === $command && in_array($package, $arguments, true)) {
                self::assertTrue(true);

                return;
            }
        }

        self::fail(sprintf('Composer command %s for %s was not logged.', $command, $package));
    }

    private function assertComposerCommandDoesNotExist(string $command): void
    {
        foreach ($this->composerCommands() as $arguments) {
            if (($arguments[0] ?? null) === $command) {
                self::fail(sprintf('Composer command %s was unexpectedly logged.', $command));
            }
        }

        self::assertTrue(true);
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