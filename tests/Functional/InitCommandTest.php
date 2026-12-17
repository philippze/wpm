<?php

declare(strict_types=1);

namespace Wpm\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Application;

final class InitCommandTest extends TestCase
{
    private string $projectDir;
    private string $composerLog;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-init-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir);
        $this->composerLog = $this->projectDir . '/composer.log';
        $this->setEnvironment('WPM_COMPOSER', dirname(__DIR__) . '/Fixtures/bin/composer');
        $this->setEnvironment('WPM_FAKE_COMPOSER_LOG', $this->composerLog);
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '0');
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

    public function testCreatesManifestWithWildcardDefaultWithoutWordPress(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'init', '-y' => true], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(
            "{\n    \"core\": \"*\",\n    \"plugins\": {},\n    \"themes\": {}\n}\n",
            file_get_contents($this->projectDir . '/wpackage.json')
        );
        self::assertStringContainsString('Wrote ', $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/vendor/bin/wp');
        self::assertContains(
            ['require', 'wp-cli/wp-cli-bundle:*', '--no-interaction'],
            $this->composerCommands()
        );
    }

    public function testCreatesHtaccessThatRoutesRequestsToWebDirectory(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'init', '-y' => true], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertSame(
            "RewriteEngine On\nRewriteCond %{ENV:REDIRECT_STATUS} ^$\nRewriteRule ^(.*)$ web/$1 [L]\n",
            file_get_contents($this->projectDir . '/.htaccess')
        );
    }

    public function testDoesNotOverwriteExistingHtaccess(): void
    {
        $existingHtaccess = "Existing rules\n";
        file_put_contents($this->projectDir . '/.htaccess', $existingHtaccess);
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'init', '-y' => true], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertSame($existingHtaccess, file_get_contents($this->projectDir . '/.htaccess'));
    }

    public function testSkipsWpCliRequirementWhenAlreadyInComposerJson(): void
    {
        file_put_contents(
            $this->projectDir . '/composer.json',
            '{"require":{"wp-cli/wp-cli-bundle":"^2.10"}}' . "\n"
        );
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'init', '-y' => true], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertFileDoesNotExist($this->composerLog);
        self::assertFileDoesNotExist($this->projectDir . '/vendor/bin/wp');
    }

    public function testKeepsManifestAndShowsManualCommandWhenWpCliInstallFails(): void
    {
        $this->setEnvironment('WPM_FAKE_COMPOSER_FAIL', '1');
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'init', '-y' => true], ['decorated' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertFileExists($this->projectDir . '/wpackage.json');
        self::assertStringContainsString('composer require wp-cli/wp-cli-bundle', $tester->getDisplay());
    }

    public function testUsesExistingWordPressVersionAsPromptDefault(): void
    {
        mkdir($this->projectDir . '/web/wp-includes', 0777, true);
        file_put_contents(
            $this->projectDir . '/web/wp-includes/version.php',
            "<?php\n\$wp_version = '6.9.1';\n"
        );
        $tester = $this->createApplicationTester();
        $tester->setInputs(['', '', '', '']);

        $status = $tester->run(['command' => 'init'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('^6.9', file_get_contents($this->projectDir . '/wpackage.json'));
        self::assertStringContainsString('Detected WordPress 6.9.1 in web/.', $tester->getDisplay());
        self::assertStringContainsString('WordPress core version constraint [^6.9]: ', $tester->getDisplay());
    }

    public function testPromptShowsHintAndWildcardDefault(): void
    {
        $tester = $this->createApplicationTester();
        $tester->setInputs(['', '', '', '']);

        $status = $tester->run(['command' => 'init'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString(
            "Use a Composer version constraint, e.g. ^6.9, ~6.9.0 or * for any version.\nWordPress core version constraint [*]: ",
            $tester->getDisplay()
        );
        self::assertStringContainsString('Production site URL (WP_SITEURL), e.g. https://www.example.com (leave blank to skip): ', $tester->getDisplay());
        self::assertStringNotContainsString('Detected WordPress', $tester->getDisplay());
        self::assertStringContainsString('"core": "*"', file_get_contents($this->projectDir . '/wpackage.json'));
    }

    public function testAcceptsCustomConstraintAndRetriesInvalidInput(): void
    {
        $tester = $this->createApplicationTester();
        $tester->setInputs(['not a constraint', '^6.7', '', '', '']);

        $status = $tester->run(['command' => 'init'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('"core": "^6.7"', file_get_contents($this->projectDir . '/wpackage.json'));
        self::assertStringContainsString('not a valid version constraint', $tester->getDisplay());
    }

    public function testPromptsForSiteUrlAndRetriesInvalidInput(): void
    {
        $tester = $this->createApplicationTester();
        $tester->setInputs(['', 'https://example.com?preview=1', 'https://www.example.com/', '', '']);

        $status = $tester->run(['command' => 'init'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertStringContainsString('without credentials, query, or fragment', $tester->getDisplay());
        self::assertStringContainsString('"siteurl": "https://www.example.com"', file_get_contents($this->projectDir . '/wpackage.json'));
        self::assertStringContainsString('Production SSH location, e.g. user@host:/var/www/mysite (leave blank to skip): ', $tester->getDisplay());
        self::assertStringContainsString('Composer file path on the production server (leave blank to skip): ', $tester->getDisplay());
    }

    public function testAcceptsSiteUrlOptionWithYesAndRejectsInvalidOption(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'init', '-y' => true, '--siteurl' => 'https://www.example.com/'],
            ['decorated' => false]
        );

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://www.example.com', $manifest['production']['siteurl']);

        unlink($this->projectDir . '/wpackage.json');
        $invalidTester = $this->createApplicationTester();
        $invalidStatus = $invalidTester->run(
            ['command' => 'init', '-y' => true, '--siteurl' => 'ftp://www.example.com'],
            ['decorated' => false]
        );

        self::assertSame(Command::FAILURE, $invalidStatus);
        self::assertStringContainsString('HTTP or HTTPS URL', $invalidTester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/wpackage.json');
    }

    public function testAcceptsProductionOptionsWithoutInteraction(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            [
                'command' => 'init',
                '-y' => true,
                '--siteurl' => 'https://www.example.com/',
                '--production-ssh' => 'deploy@example.com:/var/www/site/',
                '--production-composer' => '/home/www/bin/composer',
            ],
            ['decorated' => false]
        );

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        $manifest = json_decode((string) file_get_contents($this->projectDir . '/wpackage.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'siteurl' => 'https://www.example.com',
            'ssh' => 'deploy@example.com:/var/www/site',
            'composer' => '/home/www/bin/composer',
        ], $manifest['production']);
    }

    public function testRetriesInvalidProductionSshInput(): void
    {
        $tester = $this->createApplicationTester();
        $tester->setInputs(['', '', 'user@host:2222:/var/www/site', 'user@host:/var/www/site/', '']);

        $status = $tester->run(['command' => 'init'], ['decorated' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertStringContainsString('must use [user@]host:/absolute/path without ports', $tester->getDisplay());
        self::assertStringContainsString('"ssh": "user@host:/var/www/site"', file_get_contents($this->projectDir . '/wpackage.json'));
    }

    public function testRejectsInvalidProductionComposerOption(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'init', '-y' => true, '--production-composer' => 'composer'],
            ['decorated' => false]
        );

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('absolute file path', $tester->getDisplay());
        self::assertFileDoesNotExist($this->projectDir . '/wpackage.json');
    }

    public function testDoesNotOverwriteExistingManifest(): void
    {
        file_put_contents($this->projectDir . '/wpackage.json', 'keep me');
        $tester = $this->createApplicationTester();

        $status = $tester->run(['command' => 'init', '--yes' => true], ['decorated' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertSame('keep me', file_get_contents($this->projectDir . '/wpackage.json'));
        self::assertStringContainsString('already exists', $tester->getDisplay());
    }

    public function testNoInteractionUsesValidDefault(): void
    {
        $tester = $this->createApplicationTester();

        $status = $tester->run(
            ['command' => 'init', '--no-interaction' => true],
            ['decorated' => false]
        );

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('"core": "*"', file_get_contents($this->projectDir . '/wpackage.json'));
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