<?php

declare(strict_types=1);

namespace Wpm\Tests\Unit\Environment;

use PHPUnit\Framework\TestCase;
use Wpm\Environment\WordPressDetector;

final class WordPressDetectorTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wpm-wordpress-detector-' . bin2hex(random_bytes(8));
        mkdir($this->projectDir . '/web/wp-includes', 0777, true);
    }

    protected function tearDown(): void
    {
        $versionFile = $this->projectDir . '/web/wp-includes/version.php';
        if (is_file($versionFile)) {
            unlink($versionFile);
        }

        rmdir($this->projectDir . '/web/wp-includes');
        rmdir($this->projectDir . '/web');
        rmdir($this->projectDir);
    }

    public function testSuggestsMajorMinorConstraintFromWordPressVersion(): void
    {
        file_put_contents(
            $this->projectDir . '/web/wp-includes/version.php',
            "<?php\n\$wp_version = '6.9.1';\n"
        );

        $detector = new WordPressDetector($this->projectDir);

        self::assertSame('6.9.1', $detector->detectVersion());
        self::assertSame('^6.9', $detector->suggestConstraint());
    }

    public function testUsesWildcardWhenWordPressIsMissing(): void
    {
        $detector = new WordPressDetector($this->projectDir);

        self::assertNull($detector->detectVersion());
        self::assertSame('*', $detector->suggestConstraint());
    }

    public function testDoesNotExecuteVersionFile(): void
    {
        file_put_contents(
            $this->projectDir . '/web/wp-includes/version.php',
            "<?php\n\$wp_version = '6.9.1';\nfile_put_contents(" . var_export($this->projectDir . '/unexpected', true) . ", 'executed');\n"
        );

        (new WordPressDetector($this->projectDir))->detectVersion();

        self::assertFileDoesNotExist($this->projectDir . '/unexpected');
    }
}