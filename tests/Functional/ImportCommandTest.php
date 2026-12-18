<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Application;
use Wpm\Infrastructure\FileChecksums;

final class ImportCommandTest extends TestCase
{
    private string $projectDir;
    private string $composerLog;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-import-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir);
        $this->composerLog = $this->projectDir . '/composer.log';
        file_put_contents($this->projectDir . '/wpackage.json', "{\n    \"core\": \"*\",\n    \"plugins\": {},\n    \"themes\": {}\n}\n");
        $this->setEnvironment('WPM_COMPOSER', dirname(__DIR__) . '/Fixtures/bin/composer');
        $this->setEnvironment('WPM_FAKE_COMPOSER_LOG', $this->composerLog);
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

    public function testImportsPluginWithoutChangingFilesOrCallingComposer(): void
    {
        $directory = $this->createPackage('plugin', 'updraftplus', '2.26.8');
        $before = (new FileChecksums())->hash($directory);

        $tester = $this->runCommand(['command' => 'import', 'type' => 'plugin', 'names' => ['updraftplus']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame($before, (new FileChecksums())->hash($directory));
        self::assertFileDoesNotExist($directory . '/.gitignore');
        self::assertFileDoesNotExist($this->composerLog);

        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('*', $manifest['plugins']['updraftplus']);
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('files', $lock['plugins']['updraftplus']['source']);
        self::assertSame('2.26.8', $lock['plugins']['updraftplus']['version']);
        self::assertSame($before, $lock['plugins']['updraftplus']['hash']);
        self::assertStringContainsString('No production.ssh is configured', $tester->getDisplay());
    }

    public function testImportsTheme(): void
    {
        $directory = $this->createPackage('theme', 'custom-theme', '1.4.0');

        $tester = $this->runCommand(['command' => 'import', 'type' => 'theme', 'names' => ['custom-theme']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('files', json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR)['themes']['custom-theme']['source']);
        self::assertSame('*', json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR)['themes']['custom-theme']);
        self::assertFileExists($directory . '/style.css');
    }

    public function testMissingDirectoryDoesNotPreventImportingOtherPackages(): void
    {
        $this->createPackage('plugin', 'existing-plugin', '1.0.0');

        $tester = $this->runCommand([
            'command' => 'import',
            'type' => 'plugin',
            'names' => ['missing-plugin', 'existing-plugin'],
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Package directory', $tester->getDisplay());
        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('existing-plugin', $manifest['plugins']);
        self::assertArrayNotHasKey('missing-plugin', $manifest['plugins']);
    }

    public function testRefusesComposerManagedPackage(): void
    {
        $this->createPackage('plugin', 'composer-plugin', '1.0.0');
        file_put_contents($this->projectDir . '/composer.json', json_encode([
            'require' => ['wp-plugin/composer-plugin' => '*'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $tester = $this->runCommand(['command' => 'import', 'type' => 'plugin', 'names' => ['composer-plugin']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('required by Composer', $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/wpackage-lock.json');
    }

    public function testReimportRequiresConfirmationForChangesAndForceAcceptsThem(): void
    {
        $directory = $this->createPackage('plugin', 'my-plugin', '1.0.0');
        $this->runCommand(['command' => 'import', 'type' => 'plugin', 'names' => ['my-plugin']]);
        $lockPath = $this->projectDir . '/wpackage-lock.json';
        $oldLock = file_get_contents($lockPath);
        file_put_contents($directory . '/settings.txt', 'local edit');

        $declined = $this->runCommand(
            ['command' => 'import', 'type' => 'plugin', 'names' => ['my-plugin']],
            ['decorated' => false, 'interactive' => false]
        );

        self::assertSame(Command::FAILURE, $declined->getStatusCode());
        self::assertStringContainsString('differ from the previously imported package', $declined->getDisplay());
        self::assertSame($oldLock, file_get_contents($lockPath));

        $forced = $this->runCommand([
            'command' => 'import',
            'type' => 'plugin',
            'names' => ['my-plugin'],
            '--force' => true,
        ], ['decorated' => false, 'interactive' => false]);

        self::assertSame(Command::SUCCESS, $forced->getStatusCode(), $forced->getDisplay());
        $newLock = json_decode((string) file_get_contents($lockPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotSame(json_decode($oldLock, true, 512, JSON_THROW_ON_ERROR)['plugins']['my-plugin']['hash'], $newLock['plugins']['my-plugin']['hash']);
        self::assertSame('local edit', file_get_contents($directory . '/settings.txt'));
    }

    public function testReimportCanMigrateAnExistingZipLockEntryToFiles(): void
    {
        $directory = $this->createPackage('plugin', 'old-zip-plugin', '1.0.0');
        $hash = (new FileChecksums())->hash($directory);
        file_put_contents($this->projectDir . '/wpackage-lock.json', json_encode([
            'core' => null,
            'plugins' => ['old-zip-plugin' => ['source' => 'zip', 'version' => '1.0.0', 'hash' => $hash]],
            'themes' => (object) [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $tester = $this->runCommand(['command' => 'import', 'type' => 'plugin', 'names' => ['old-zip-plugin']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('files', json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR)['plugins']['old-zip-plugin']['source']);
    }

    public function testUpdateStillSkipsLegacyZipLockEntries(): void
    {
        $directory = $this->createPackage('plugin', 'legacy-zip-plugin', '1.0.0');
        $hash = (new FileChecksums())->hash($directory);
        file_put_contents($this->projectDir . '/wpackage.json', json_encode([
            'core' => '*',
            'plugins' => ['legacy-zip-plugin' => '*'],
            'themes' => (object) [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        file_put_contents($this->projectDir . '/wpackage-lock.json', json_encode([
            'core' => null,
            'plugins' => ['legacy-zip-plugin' => ['source' => 'zip', 'version' => '1.0.0', 'hash' => $hash]],
            'themes' => (object) [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $tester = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => ['legacy-zip-plugin']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('managed as local files, skipped', $tester->getDisplay());
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testDryRunListsUnmanagedPackagesWithoutChangingFiles(): void
    {
        $pluginDirectory = $this->createPackage('plugin', 'custom-plugin', '1.0.0');
        $themeDirectory = $this->createPackage('theme', 'custom-theme', '2.0.0');
        $pluginsDirectory = $this->projectDir . '/web/wp-content/plugins';
        file_put_contents($pluginsDirectory . '/readme.txt', 'not a package directory');
        mkdir($pluginsDirectory . '/invalid-plugin', 0777, true);
        file_put_contents($pluginsDirectory . '/invalid-plugin/invalid-plugin.php', "<?php\n/*\nVersion: 1.0.0\n*/\n");
        symlink($pluginDirectory, $pluginsDirectory . '/linked-plugin');
        $before = [
            'manifest' => file_get_contents($this->projectDir . '/wpackage.json'),
            'plugin' => (new FileChecksums())->hash($pluginDirectory),
            'theme' => (new FileChecksums())->hash($themeDirectory),
        ];

        $tester = $this->runCommand(['command' => 'import', '--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('plugin custom-plugin', $tester->getDisplay());
        self::assertStringContainsString('theme custom-theme', $tester->getDisplay());
        self::assertStringContainsString('Skipping plugin invalid-plugin', $tester->getDisplay());
        self::assertStringNotContainsString('linked-plugin', $tester->getDisplay());
        self::assertStringContainsString('Composer packages will be installed through Composer when available.', $tester->getDisplay());
        self::assertSame($before['manifest'], file_get_contents($this->projectDir . '/wpackage.json'));
        self::assertSame($before['plugin'], (new FileChecksums())->hash($pluginDirectory));
        self::assertSame($before['theme'], (new FileChecksums())->hash($themeDirectory));
        self::assertFileDoesNotExist($this->projectDir . '/wpackage-lock.json');
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testForceImportsAllUnmanagedPackagesAndSkipsManagedAndComposerRequiredPackages(): void
    {
        $this->createPackage('plugin', 'new-plugin', '1.0.0');
        $this->createPackage('plugin', 'managed-plugin', '1.0.0');
        $this->createPackage('plugin', 'composer-plugin', '1.0.0');
        $this->createPackage('theme', 'new-theme', '2.0.0');
        $this->setEnvironment('WPM_FAKE_MISSING_PACKAGES', 'wp-plugin/new-plugin,wp-theme/new-theme');
        file_put_contents($this->projectDir . '/composer.json', json_encode([
            'require' => ['wp-plugin/composer-plugin' => '*'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        file_put_contents($this->projectDir . '/wpackage-lock.json', json_encode([
            'core' => null,
            'plugins' => ['managed-plugin' => ['source' => 'files', 'version' => '1.0.0', 'hash' => 'sha256:managed']],
            'themes' => (object) [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $tester = $this->runCommand(['command' => 'import', '--force' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('new-plugin', $manifest['plugins']);
        self::assertArrayHasKey('new-theme', $manifest['themes']);
        self::assertArrayNotHasKey('managed-plugin', $manifest['plugins']);
        self::assertArrayNotHasKey('composer-plugin', $manifest['plugins']);
        self::assertArrayHasKey('new-plugin', $lock['plugins']);
        self::assertArrayHasKey('managed-plugin', $lock['plugins']);
        self::assertArrayNotHasKey('composer-plugin', $lock['plugins']);
        self::assertStringContainsString('new-plugin', (string) file_get_contents($this->composerLog));
        self::assertStringContainsString('new-theme', (string) file_get_contents($this->composerLog));
    }

    public function testBulkImportUsesComposerWhenAvailableAndFallsBackToFilesWhenUnavailable(): void
    {
        $availableDirectory = $this->createPackage('plugin', 'available-plugin', '1.0.0');
        file_put_contents($availableDirectory . '/available-plugin.php', "<?php\n/*\nPlugin Name: Fake available-plugin\nVersion: 1.0.0\n*/\n");
        unlink($availableDirectory . '/settings.txt');
        file_put_contents($availableDirectory . '/assets.txt', 'assets for 1.0.0');
        file_put_contents($availableDirectory . '/obsolete.txt', 'obsolete');
        $unavailableDirectory = $this->createPackage('plugin', 'premium-plugin', '1.0.0');
        $this->setEnvironment('WPM_FAKE_MISSING_PACKAGES', 'wp-plugin/premium-plugin');

        $tester = $this->runCommand(['command' => 'import', '--force' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('composer', $lock['plugins']['available-plugin']['source']);
        self::assertSame('files', $lock['plugins']['premium-plugin']['source']);
        self::assertStringContainsString('available-plugin', (string) file_get_contents($this->composerLog));
        self::assertSame('package settings', file_get_contents($unavailableDirectory . '/settings.txt'));
    }

    public function testBulkImportForceDoesNotOverwriteChangedComposerPackage(): void
    {
        $directory = $this->createPackage('plugin', 'changed-plugin', '1.0.0');
        file_put_contents($directory . '/settings.txt', 'local edit');

        $tester = $this->runCommand(['command' => 'import', '--force' => true], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('differ from installed version', $tester->getDisplay());
        self::assertSame('local edit', file_get_contents($directory . '/settings.txt'));
        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('changed-plugin', $manifest['plugins']);
        self::assertFileDoesNotExist($this->projectDir . '/wpackage-lock.json');
    }

    public function testMissingComposerDoesNotFallBackToLocalImport(): void
    {
        $this->createPackage('plugin', 'custom-plugin', '1.0.0');
        $this->setEnvironment('PATH', '');
        $this->setEnvironment('WPM_COMPOSER', $this->projectDir . '/missing-composer');

        $tester = $this->runCommand(['command' => 'import', '--force' => true], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Composer executable could not be found', $tester->getDisplay());
        self::assertSame([], json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR)['plugins']);
        self::assertFileDoesNotExist($this->projectDir . '/wpackage-lock.json');
    }

    public function testBulkImportRequiresConfirmationWhenNonInteractive(): void
    {
        $this->createPackage('plugin', 'custom-plugin', '1.0.0');

        $tester = $this->runCommand(['command' => 'import'], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('use --force to import all packages', strtolower($tester->getDisplay()));
        self::assertSame([], json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR)['plugins']);
        self::assertFileDoesNotExist($this->projectDir . '/wpackage-lock.json');
    }

    private function createPackage(string $type, string $name, string $version): string
    {
        $directory = $this->projectDir . '/web/wp-content/' . ($type === 'plugin' ? 'plugins' : 'themes') . '/' . $name;
        mkdir($directory, 0777, true);
        if ($type === 'plugin') {
            file_put_contents($directory . '/' . $name . '.php', sprintf("<?php\n/*\nPlugin Name: %s\nVersion: %s\n*/\n", $name, $version));
        } else {
            file_put_contents($directory . '/style.css', sprintf("/*\nTheme Name: %s\nVersion: %s\n*/\n", $name, $version));
        }
        file_put_contents($directory . '/settings.txt', 'package settings');

        return $directory;
    }

    private function runCommand(array $arguments, array $options = []): ApplicationTester
    {
        $application = new Application($this->projectDir);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run($arguments, $options + ['decorated' => false]);

        return $tester;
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