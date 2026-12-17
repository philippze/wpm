<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Application;

final class ProductionUpdateCommandTest extends TestCase
{
    private string $projectDir;
    private string $productionDir;
    private string $zipDir;
    private string $composerLog;
    private string $sshLog;
    private string $wpLog;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-production-update-' . bin2hex(random_bytes(8));
        $this->productionDir = $this->projectDir . '/production';
        $this->zipDir = $this->projectDir . '/archives';
        mkdir($this->projectDir);
        mkdir($this->productionDir);
        mkdir($this->zipDir);
        $this->composerLog = $this->projectDir . '/composer.log';
        $this->sshLog = $this->projectDir . '/ssh.log';
        $this->wpLog = $this->projectDir . '/wp.log';

        $this->setEnvironment('WPM_COMPOSER', dirname(__DIR__) . '/Fixtures/bin/composer');
        $this->setEnvironment('WPM_FAKE_COMPOSER_LOG', $this->composerLog);
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '0');
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '2.2.5');
        $this->setEnvironment('WPM_SSH', dirname(__DIR__) . '/Fixtures/bin/ssh');
        $this->setEnvironment('WPM_FAKE_SSH_LOG', $this->sshLog);
        $this->setEnvironment('WPM_FAKE_SSH_FAIL', '0');
        $this->setEnvironment('WPM_FAKE_WP_LOG', $this->wpLog);
        $this->setEnvironment('WPM_FAKE_WP_RESULTS', '{}');
        $this->createFakeWpCli();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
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

    public function testUpdateDownloadsPluginAndThemeArchivesInOneProductionEval(): void
    {
        $this->writeManifest(['premium-plugin' => '*'], ['premium-theme' => '*']);
        $pluginV1 = $this->createZip('premium-plugin', [
            'premium-plugin.php' => "<?php\n/*\nPlugin Name: Premium Plugin\nVersion: 1.0.0\n*/\n",
            'asset.txt' => 'v1',
        ], 'plugin-v1.zip');
        $themeV1 = $this->createZip('premium-theme', [
            'style.css' => "/*\nTheme Name: Premium Theme\nVersion: 1.0.0\n*/\n",
            'asset.txt' => 'v1',
        ], 'theme-v1.zip');
        $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$pluginV1]]);
        $this->runCommand(['command' => 'install', 'type' => 'theme', 'names' => [$themeV1]]);

        $pluginV2 = $this->createZip('premium-plugin', [
            'premium-plugin.php' => "<?php\n/*\nPlugin Name: Premium Plugin\nVersion: 2.0.0\n*/\n",
            'asset.txt' => 'v2',
        ], 'plugin-v2.zip');
        $themeV2 = $this->createZip('premium-theme', [
            'style.css' => "/*\nTheme Name: Premium Theme\nVersion: 2.0.0\n*/\n",
            'asset.txt' => 'v2',
        ], 'theme-v2.zip');
        $remotePluginZip = $this->productionDir . '/plugin-update.zip';
        $remoteThemeZip = $this->productionDir . '/theme-update.zip';
        copy($pluginV2, $remotePluginZip);
        copy($themeV2, $remoteThemeZip);
        $this->setWpResults([
            'plugin:premium-plugin' => ['status' => 'update', 'version' => '2.0.0', 'path' => $remotePluginZip],
            'theme:premium-theme' => ['status' => 'update', 'version' => '2.0.0', 'path' => $remoteThemeZip],
        ]);

        $tester = $this->runCommand(['command' => 'update']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('v2', file_get_contents($this->projectDir . '/web/wp-content/plugins/premium-plugin/asset.txt'));
        self::assertSame('v2', file_get_contents($this->projectDir . '/web/wp-content/themes/premium-theme/asset.txt'));
        $lock = json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.0.0', $lock['plugins']['premium-plugin']['version']);
        self::assertSame('2.0.0', $lock['themes']['premium-theme']['version']);
        self::assertFileDoesNotExist($remotePluginZip);
        self::assertFileDoesNotExist($remoteThemeZip);
        self::assertCount(1, file($this->wpLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $wpInvocation = json_decode((string) file_get_contents($this->wpLog), true, 512, JSON_THROW_ON_ERROR);
        self::assertContains('plugin:premium-plugin', $wpInvocation);
        self::assertContains('theme:premium-theme', $wpInvocation);
        self::assertStringContainsString('download_package', file_get_contents($this->projectDir . '/production/vendor/bin/wp'));
        self::assertCount(3, file($this->sshLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    public function testReportsProductionPackageAlreadyUpToDate(): void
    {
        $this->writeManifest(['premium-plugin' => '*']);
        $archive = $this->createZip('premium-plugin', [
            'premium-plugin.php' => "<?php\n/*\nPlugin Name: Premium Plugin\nVersion: 1.0.0\n*/\n",
        ]);
        $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$archive]]);
        $this->setWpResults(['plugin:premium-plugin' => ['status' => 'current', 'version' => '1.2.0']]);

        $tester = $this->runCommand(
            ['command' => 'update', 'type' => 'plugin', 'names' => ['premium-plugin']],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('already up to date on production (1.2.0)', $tester->getDisplay());
        self::assertStringContainsString('production has version 1.2.0, while wpackage-lock.json records 1.0.0', $tester->getDisplay());
        self::assertCount(1, file($this->wpLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    public function testMissingProductionWpCliFailsWithInstallInstructions(): void
    {
        $this->writeManifest(['premium-plugin' => '*']);
        $archive = $this->createZip('premium-plugin', [
            'premium-plugin.php' => "<?php\n/*\nPlugin Name: Premium Plugin\nVersion: 1.0.0\n*/\n",
        ]);
        $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$archive]]);
        unlink($this->productionDir . '/vendor/bin/wp');

        $tester = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => ['premium-plugin']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('wp-cli was not found', $tester->getDisplay());
        self::assertStringContainsString('composer require wp-cli/wp-cli-bundle', $tester->getDisplay());
    }

    public function testSshFailureDoesNotPreventComposerPackageUpdate(): void
    {
        $this->writeManifest(['akismet' => '*', 'premium-plugin' => '*']);
        $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => ['akismet']]);
        $archive = $this->createZip('premium-plugin', [
            'premium-plugin.php' => "<?php\n/*\nPlugin Name: Premium Plugin\nVersion: 1.0.0\n*/\n",
        ]);
        $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$archive]]);
        $this->setEnvironment('WPM_FAKE_PACKAGE_VERSION', '3.0.0');
        $this->setEnvironment('WPM_FAKE_SSH_FAIL', '1');

        $tester = $this->runCommand(['command' => 'update']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('SSH could not connect', $tester->getDisplay());
        self::assertSame('3.0.0', json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR)['plugins']['akismet']['version']);
        self::assertContains(
            ['update', 'wp-plugin/akismet', '--no-interaction', '--no-progress'],
            $this->composerCommands()
        );
    }

    public function testUpdateByNameUsesProductionZipAndMissingProductionConfigurationKeepsSkipBehavior(): void
    {
        $this->writeManifest(['premium-plugin' => '*']);
        $archive = $this->createZip('premium-plugin', [
            'premium-plugin.php' => "<?php\n/*\nPlugin Name: Premium Plugin\nVersion: 1.0.0\n*/\n",
        ], 'plugin-v1.zip');
        $this->runCommand(['command' => 'install', 'type' => 'plugin', 'names' => [$archive]]);
        $updatedArchive = $this->createZip('premium-plugin', [
            'premium-plugin.php' => "<?php\n/*\nPlugin Name: Premium Plugin\nVersion: 1.5.0\n*/\n",
        ], 'plugin-v1-5.zip');
        $remoteZip = $this->productionDir . '/update.zip';
        copy($updatedArchive, $remoteZip);
        $this->setWpResults(['plugin:premium-plugin' => ['status' => 'update', 'version' => '1.5.0', 'path' => $remoteZip]]);

        $remoteTester = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => ['premium-plugin']]);

        self::assertSame(Command::SUCCESS, $remoteTester->getStatusCode(), $remoteTester->getDisplay());
        self::assertSame('1.5.0', json_decode((string) file_get_contents($this->projectDir . '/wpackage-lock.json'), true, 512, JSON_THROW_ON_ERROR)['plugins']['premium-plugin']['version']);

        $this->writeManifest(['premium-plugin' => '*'], [], false);
        file_put_contents($this->sshLog, '');
        $localTester = $this->runCommand(['command' => 'update', 'type' => 'plugin', 'names' => ['premium-plugin']]);

        self::assertSame(Command::SUCCESS, $localTester->getStatusCode(), $localTester->getDisplay());
        self::assertStringContainsString('managed as local files, skipped', $localTester->getDisplay());
        self::assertSame('', file_get_contents($this->sshLog));
    }

    private function writeManifest(array $plugins = [], array $themes = [], bool $withProduction = true): void
    {
        $manifest = [
            'core' => '*',
            'plugins' => $plugins === [] ? new \stdClass() : $plugins,
            'themes' => $themes === [] ? new \stdClass() : $themes,
        ];
        if ($withProduction) {
            $manifest = ['production' => ['ssh' => 'deploy@example.com:' . $this->productionDir]] + $manifest;
        }

        file_put_contents(
            $this->projectDir . '/wpackage.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
        );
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

    private function createFakeWpCli(): void
    {
        $binary = $this->productionDir . '/vendor/bin/wp';
        mkdir(dirname($binary), 0777, true);
        file_put_contents($binary, <<<'PHP'
#!/usr/bin/env php
<?php
declare(strict_types=1);

$arguments = array_slice($argv, 1);
$script = stream_get_contents(STDIN);
if (($arguments[0] ?? null) !== '--path=web' || ($arguments[1] ?? null) !== 'eval-file' || ($arguments[2] ?? null) !== '-') {
    fwrite(STDERR, "Unexpected fake wp-cli invocation.\n");
    exit(80);
}
if (!str_contains($script, 'get_site_transient') || !str_contains($script, 'download_package')) {
    fwrite(STDERR, "Unexpected PHP payload.\n");
    exit(81);
}
file_put_contents(getenv('WPM_FAKE_WP_LOG'), json_encode($arguments, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
$results = json_decode(getenv('WPM_FAKE_WP_RESULTS'), true, 512, JSON_THROW_ON_ERROR);
echo "WPM_PRODUCTION_UPDATE_RESULT_START\n";
echo json_encode($results, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
echo "\nWPM_PRODUCTION_UPDATE_RESULT_END\n";
PHP
        );
        chmod($binary, 0755);
    }

    private function setWpResults(array $results): void
    {
        $this->setEnvironment('WPM_FAKE_WP_RESULTS', json_encode($results, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function runCommand(array $arguments, array $options = []): ApplicationTester
    {
        $application = new Application($this->projectDir);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run($arguments, $options + ['decorated' => false, 'interactive' => false]);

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