<?php

declare(strict_types=1);

namespace Wpm\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Wpm\Infrastructure\FileChecksums;

final class FileChecksumsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/wpm-checksums-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testCollectsSha256ChecksumsButIgnoresRootGitIgnore(): void
    {
        mkdir($this->directory . '/nested');
        file_put_contents($this->directory . '/file.txt', 'content');
        file_put_contents($this->directory . '/.gitignore', "*\n");
        file_put_contents($this->directory . '/nested/.gitignore', 'nested');

        $checksums = (new FileChecksums())->collect($this->directory);

        self::assertSame(hash('sha256', 'content'), $checksums['file.txt']);
        self::assertSame(hash('sha256', 'nested'), $checksums['nested/.gitignore']);
        self::assertArrayNotHasKey('.gitignore', $checksums);
    }

    public function testHashIgnoresRootGitIgnoreAndIsIndependentOfFileOrder(): void
    {
        $first = $this->directory . '/first';
        $second = $this->directory . '/second';
        mkdir($first);
        mkdir($second);
        file_put_contents($first . '/b.txt', 'second');
        file_put_contents($first . '/a.txt', 'first');
        file_put_contents($first . '/.gitignore', "*\n");
        file_put_contents($second . '/a.txt', 'first');
        file_put_contents($second . '/b.txt', 'second');
        file_put_contents($second . '/.gitignore', 'different');

        $checksums = new FileChecksums();
        $hash = $checksums->hash($first);

        self::assertMatchesRegularExpression('/^sha256:[a-f0-9]{64}$/', $hash);
        self::assertSame($hash, $checksums->hash($second));
    }

    public function testHashChangesWhenFilesAreRenamedOrContentsChange(): void
    {
        $path = $this->directory . '/file.txt';
        file_put_contents($path, 'content');
        $checksums = new FileChecksums();
        $originalHash = $checksums->hash($this->directory);

        rename($path, $this->directory . '/renamed.txt');
        $renamedHash = $checksums->hash($this->directory);
        self::assertNotSame($originalHash, $renamedHash);

        file_put_contents($this->directory . '/renamed.txt', 'changed content');
        self::assertNotSame($renamedHash, $checksums->hash($this->directory));
    }
}