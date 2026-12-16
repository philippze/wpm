<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Application;

final class ZipPackageCommandTest extends TestCase
{
    private string $projectDir;
    private string $zipDir;
    private string $composerLog;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-zip-project-' . bin2hex(random_bytes(8));
        $this->zipDir = sys_get_temp_dir() . '/wpm-zip-archives-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir);
        mkdir($this->zipDir);
        $this->composerLog = $this->projectDir . '/composer.log';
        file_put_contents($this->projectDir . '/wpackage.json', "{\n    \"core\": \"*\",\n    \"plugins\": {},\n    \"themes\": {}\n}\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove([$this->projectDir, $this->zipDir]);
        foreach ($this->originalEnvironment as $name => [$environmentValue, $wasInEnv, $envValue, $wasInServer, $serverValue]) {
            if ($environmentValue === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $environmentValue);
            }
            if ($wasInEnv) {
                $_ENV[$name] = $envValue;
            } else {
                unset($_ENV[$name]);
            }
            if ($wasInServer) {
                $_SERVER[$name] = $serverValue;
            } else {
                unset($_SERVER[$name]);
            }
        }
    }

    public function testInstallsPluginFromZipWithoutComposerOrGitIgnore(): void
    {
        $zip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.2.3\n*/\n",
            'assets/readme.txt' => 'package file',
        ]);

        $tester = $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$zip]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $target = $this->projectDir . '/web/wp-content/plugins/my-plugin';
        self::assertSame('package file', file_get_contents($target . '/assets/readme.txt'));
        self::assertFileDoesNotExist($target . '/.gitignore');
        self::assertFileDoesNotExist($this->composerLog);

        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('*', $manifest['plugins']['my-plugin']);
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('files', $lock['plugins']['my-plugin']['source']);
        self::assertSame('1.2.3', $lock['plugins']['my-plugin']['version']);
        self::assertStringStartsWith('sha256:', $lock['plugins']['my-plugin']['hash']);
        self::assertArrayNotHasKey('checksums', $lock['plugins']['my-plugin']);
        self::assertStringContainsString('Commit web/wp-content/plugins/my-plugin', $tester->getDisplay());
    }

    public function testInstallsZipWithoutTypeByDetectingPluginAndTheme(): void
    {
        $pluginZip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.2.3\n*/\n",
        ], 'plugin.zip');
        $themeZip = $this->createZip('my-theme', [
            'style.css' => "/*\nTheme Name: My Theme\nVersion: 2.0.0\n*/\n",
        ], 'theme.zip');

        $tester = $this->runCommand(['command' => 'install', 'type' => $pluginZip, 'names' => [$themeZip]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/web/wp-content/plugins/my-plugin/my-plugin.php');
        self::assertFileExists($this->projectDir . '/web/wp-content/themes/my-theme/style.css');
    }

    public function testUpdateZipWithoutTypeDetectsType(): void
    {
        $zip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.2.3\n*/\n",
        ]);

        $tester = $this->runCommand(['command' => 'update', 'type' => $zip]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/web/wp-content/plugins/my-plugin/my-plugin.php');
    }

    public function testZipWithoutTypeAndWithoutPackageHeaderFails(): void
    {
        $zip = $this->createZip('something', ['readme.txt' => 'no header']);

        $tester = $this->runCommand(['command' => 'install', 'type' => $zip]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('neither a plugin header', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->projectDir . '/web/wp-content/plugins/something');
    }

    public function testInstallWithUnknownTypeReportsError(): void
    {
        $tester = $this->runCommand(['command' => 'install', 'type' => 'plugins']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Unknown package type "plugins"', $tester->getDisplay());
    }

    public function testAdoptsAnIdenticalExistingPluginDirectory(): void
    {
        $zip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.2.3\n*/\n",
        ]);
        $target = $this->projectDir . '/web/wp-content/plugins/my-plugin';
        mkdir($target, 0777, true);
        file_put_contents($target . '/my-plugin.php', "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.2.3\n*/\n");

        $tester = $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$zip]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Adopted plugin my-plugin (1.2.3)', $tester->getDisplay());
        self::assertFileDoesNotExist($this->composerLog);
        self::assertSame('files', json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR)['plugins']['my-plugin']['source']);
    }

    public function testUpdateZipCanCheckExpectedNameAndSynchronizesFiles(): void
    {
        $firstZip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.0.0\n*/\n",
            'obsolete.txt' => 'old',
        ], 'first.zip');
        self::assertSame(Command::SUCCESS, $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$firstZip]])->getStatusCode());

        $updatedZip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 2.0.0\n*/\n",
            'new.txt' => 'new',
        ], 'updated.zip');
        $tester = $this->runCommand([
            'command' => 'update',
            'type' => 'plugin',
            'names' => ['my-plugin', $updatedZip],
            '--force' => true,
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/web/wp-content/plugins/my-plugin/obsolete.txt');
        self::assertSame('new', file_get_contents($this->projectDir . '/web/wp-content/plugins/my-plugin/new.txt'));
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.0.0', $lock['plugins']['my-plugin']['version']);
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testUpdateRejectsMismatchedExpectedName(): void
    {
        $zip = $this->createZip('actual-plugin', [
            'actual-plugin.php' => "<?php\n/*\nPlugin Name: Actual Plugin\nVersion: 1.0.0\n*/\n",
        ]);

        $tester = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => ['other-plugin', $zip]]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('does not match the ZIP directory name', $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/web/wp-content/plugins/actual-plugin');
    }

    public function testConstraintMismatchWarnsAndAsksForConfirmation(): void
    {
        $this->setPluginConstraint('^2.0');
        $zip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.5.0\n*/\n",
        ]);
        $tester = $this->createApplicationTester();
        $tester->setInputs(['y']);

        $status = $tester->run(['command' => 'install', 'type' => 'plugin', 'names' => [$zip]], ['decorated' => false, 'interactive' => true]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertStringContainsString('does not satisfy the manifest constraint', $tester->getDisplay());
        self::assertStringContainsString('Continue with ZIP package my-plugin? [y/N]', $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/web/wp-content/plugins/my-plugin/my-plugin.php');
    }

    public function testDowngradeWarnsAndAsksForConfirmation(): void
    {
        $firstZip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 2.0.0\n*/\n",
        ], 'first.zip');
        self::assertSame(Command::SUCCESS, $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$firstZip]])->getStatusCode());

        $olderZip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.0.0\n*/\n",
        ], 'older.zip');
        $tester = $this->createApplicationTester();
        $tester->setInputs(['n']);

        $status = $tester->run(['command' => 'update', 'type' => 'plugin', 'names' => [$olderZip]], ['decorated' => false, 'interactive' => true]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('is older than the installed version', $tester->getDisplay());
        self::assertStringContainsString('Continue with ZIP package my-plugin? [y/N]', $tester->getDisplay());
        self::assertStringContainsString('Version: 2.0.0', file_get_contents($this->projectDir . '/web/wp-content/plugins/my-plugin/my-plugin.php'));
    }

    public function testUpdateSkipsZipManagedPackageAndReportsLocalChanges(): void
    {
        $zip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.0.0\n*/\n",
        ]);
        self::assertSame(Command::SUCCESS, $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$zip]])->getStatusCode());
        file_put_contents($this->projectDir . '/web/wp-content/plugins/my-plugin/my-plugin.php', 'edited by developer');

        $tester = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => ['my-plugin']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('managed as local files, skipped', $tester->getDisplay());
        self::assertStringContainsString('skipped (files changed locally)', $tester->getDisplay());
        self::assertStringNotContainsString('Modified:', $tester->getDisplay());
        self::assertSame('edited by developer', file_get_contents($this->projectDir . '/web/wp-content/plugins/my-plugin/my-plugin.php'));
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testInstallsThemeFromZip(): void
    {
        $zip = $this->createZip('sample-theme', [
            'style.css' => "/*\nTheme Name: Sample Theme\nVersion: 1.0.0\n*/\n",
            'index.php' => '<?php',
        ]);

        $tester = $this->runCommand(['command' => 'install', 'type' => 'theme', 'names' => [$zip]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/web/wp-content/themes/sample-theme/index.php');
        self::assertFileDoesNotExist($this->projectDir . '/web/wp-content/themes/sample-theme/.gitignore');
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1.0.0', $lock['themes']['sample-theme']['version']);
        self::assertSame('*', json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR)['themes']['sample-theme']);
    }

    public function testLocalZipChangesRequireConfirmationUnlessForced(): void
    {
        $firstZip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.0.0\n*/\n",
        ], 'first.zip');
        self::assertSame(Command::SUCCESS, $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$firstZip]])->getStatusCode());
        $targetFile = $this->projectDir . '/web/wp-content/plugins/my-plugin/my-plugin.php';
        file_put_contents($targetFile, 'local edit');

        $updatedZip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 2.0.0\n*/\n",
        ], 'updated.zip');
        $declined = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => [$updatedZip]]);

        self::assertSame(Command::FAILURE, $declined->getStatusCode());
        self::assertStringContainsString('Run interactively to confirm, or use --force to overwrite.', $declined->getDisplay());
        self::assertSame('local edit', file_get_contents($targetFile));

        $forced = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => [$updatedZip], '--force' => true]);

        self::assertSame(Command::SUCCESS, $forced->getStatusCode(), $forced->getDisplay());
        self::assertStringContainsString('Version: 2.0.0', file_get_contents($targetFile));
    }

    public function testRejectsSwitchingFromZipToComposerWithoutConfiguringComposer(): void
    {
        $zip = $this->createZip('my-plugin', [
            'my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.0.0\n*/\n",
        ]);
        self::assertSame(Command::SUCCESS, $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$zip]])->getStatusCode());

        $tester = $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => ['my-plugin']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('managed as local files', $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/composer.json');
        self::assertFileDoesNotExist($this->composerLog);
    }

    public function testRejectsSwitchingFromComposerToZip(): void
    {
        $composerInstall = $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']]);
        self::assertSame(Command::SUCCESS, $composerInstall->getStatusCode(), $composerInstall->getDisplay());
        $composerVersion = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR)['plugins']['akismet']['version'];
        $zip = $this->createZip('akismet', [
            'akismet.php' => "<?php\n/*\nPlugin Name: Akismet\nVersion: 2.0.0\n*/\n",
        ]);

        $tester = $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$zip]]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Switching between Composer and file-based sources is not supported.', $tester->getDisplay());
        self::assertSame($composerVersion, json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR)['plugins']['akismet']['version']);
    }

    public function testRejectsZipSlipEntry(): void
    {
        $zip = $this->createZip('my-plugin', [
            'my-plugin/my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.0.0\n*/\n",
            '../outside.txt' => 'outside',
        ]);

        $tester = $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$zip]]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('unsafe path', strtolower($tester->getDisplay()));
        self::assertFileDoesNotExist($this->projectDir . '/outside.txt');
    }

    public function testRejectsSymbolicLinksInZip(): void
    {
        $path = $this->zipDir . '/symlink.zip';
        $archive = new \ZipArchive();
        self::assertSame(true, $archive->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $archive->addFromString('my-plugin/my-plugin.php', "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.0.0\n*/\n");
        $archive->addFromString('my-plugin/linked-file', 'link target');
        $archive->setExternalAttributesName('my-plugin/linked-file', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $archive->close();

        $tester = $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$path]]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('symbolic link', strtolower($tester->getDisplay()));
        self::assertFileDoesNotExist($this->projectDir . '/web/wp-content/plugins/my-plugin');
    }

    public function testRejectsArchivesWithMultipleTopLevelDirectories(): void
    {
        $path = $this->zipDir . '/multiple-roots.zip';
        $archive = new \ZipArchive();
        self::assertSame(true, $archive->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $archive->addFromString('first/first.php', '<?php');
        $archive->addFromString('second/second.php', '<?php');
        $archive->close();

        $tester = $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$path]]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('exactly one top-level package directory', $tester->getDisplay());
    }

    public function testIgnoresMacOsMetadataDirectory(): void
    {
        $path = $this->zipDir . '/with-metadata.zip';
        $archive = new \ZipArchive();
        self::assertSame(true, $archive->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $archive->addFromString('my-plugin/my-plugin.php', "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.0.0\n*/\n");
        $archive->addFromString('__MACOSX/._my-plugin.php', 'metadata');
        $archive->close();

        $tester = $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$path]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/web/wp-content/plugins/my-plugin/__MACOSX');
    }

    private function createZip(string $root, array $files, string $filename = 'package.zip'): string
    {
        $path = $this->zipDir . '/' . $filename;
        $archive = new \ZipArchive();
        self::assertSame(true, $archive->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($files as $name => $contents) {
            $archive->addFromString($root . '/' . $name, $contents);
        }
        $archive->close();

        return $path;
    }

    private function setPluginConstraint(string $constraint): void
    {
        file_put_contents(
            $this->projectDir . '/wpackage.json',
            json_encode(['core' => '*', 'plugins' => ['my-plugin' => $constraint], 'themes' => (object) []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
        );
    }

    private function runCommand(array $arguments): ApplicationTester
    {
        $tester = $this->createApplicationTester();
        $tester->run($arguments, ['decorated' => false, 'interactive' => false]);

        return $tester;
    }

    private function createApplicationTester(): ApplicationTester
    {
        $this->setEnvironment('WPM_COMPOSER', dirname(__DIR__) . '/Fixtures/bin/composer');
        $this->setEnvironment('WPM_FAKE_COMPOSER_LOG', $this->composerLog);
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '0');

        $application = new Application($this->projectDir);
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    private function setEnvironment(string $name, string $value): void
    {
        if (!array_key_exists($name, $this->originalEnvironment)) {
            $this->originalEnvironment[$name] = [
                getenv($name),
                array_key_exists($name, $_ENV),
                $_ENV[$name] ?? null,
                array_key_exists($name, $_SERVER),
                $_SERVER[$name] ?? null,
            ];
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}