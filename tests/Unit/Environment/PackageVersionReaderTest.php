<?php

declare(strict_types=1);

namespace Wpm\Tests\Unit\Environment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Environment\PackageVersionReader;
use Wpm\Package\PackageType;

final class PackageVersionReaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/wpm-package-version-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testReadsPluginVersionFromTheMainPluginHeader(): void
    {
        file_put_contents(
            $this->directory . '/plugin.php',
            "<?php\n/*\nPlugin Name: Example\nVersion: 1.2.3\n*/\n"
        );

        self::assertSame('1.2.3', (new PackageVersionReader())->read(PackageType::Plugin, $this->directory));
    }

    public function testReadsThemeVersionFromStyleSheetHeader(): void
    {
        file_put_contents($this->directory . '/style.css', "/*\nTheme Name: Example\nVersion: 2.3.4\n*/\n");

        self::assertSame('2.3.4', (new PackageVersionReader())->read(PackageType::Theme, $this->directory));
    }

    public function testDoesNotTreatAnUnrelatedPhpFileAsAPlugin(): void
    {
        file_put_contents($this->directory . '/readme.php', "<?php\nVersion: 1.2.3\n");

        self::assertNull((new PackageVersionReader())->read(PackageType::Plugin, $this->directory));
    }
}