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

    public function testReportsModifiedMissingAndAddedFiles(): void
    {
        $differences = (new FileChecksums())->differences(
            ['modified.txt' => 'old', 'missing.txt' => 'missing'],
            ['modified.txt' => 'new', 'added.txt' => 'added']
        );

        self::assertSame(
            ['modified' => ['modified.txt'], 'missing' => ['missing.txt'], 'added' => ['added.txt']],
            $differences
        );
    }
}