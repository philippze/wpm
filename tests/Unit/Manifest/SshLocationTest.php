<?php

declare(strict_types=1);

namespace Wpm\Tests\Unit\Manifest;

use PHPUnit\Framework\TestCase;
use Wpm\Manifest\SshLocation;

final class SshLocationTest extends TestCase
{
    public function testNormalizesSupportedLocations(): void
    {
        self::assertSame('deploy@example.com:/var/www/site', SshLocation::normalize(' deploy@example.com:/var/www/site/ '));
        self::assertSame('production:/', SshLocation::normalize('production:/'));
    }

    public function testRejectsInvalidLocations(): void
    {
        foreach (['', 'user@host:relative/path', 'user@host:2222:/var/www/site', 'user@host:~/site', 'user@host:/var/www/my site'] as $location) {
            try {
                SshLocation::normalize($location);
                self::fail(sprintf('Expected "%s" to be rejected.', $location));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}