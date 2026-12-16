<?php

declare(strict_types=1);

namespace Wpm\Tests\Unit\Manifest;

use PHPUnit\Framework\TestCase;
use Wpm\Manifest\ServerPath;

final class ServerPathTest extends TestCase
{
    public function testAcceptsAbsoluteComposerFilePath(): void
    {
        self::assertSame('/home/www/bin/composer', ServerPath::normalize(' /home/www/bin/composer '));
    }

    public function testRejectsInvalidComposerPaths(): void
    {
        foreach (['', 'composer', '~/bin/composer', '/home/www/bin/my composer', '/home/www/bin/'] as $path) {
            try {
                ServerPath::normalize($path);
                self::fail(sprintf('Expected "%s" to be rejected.', $path));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}