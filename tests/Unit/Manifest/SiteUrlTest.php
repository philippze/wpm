<?php

declare(strict_types=1);

namespace Wpm\Tests\Unit\Manifest;

use PHPUnit\Framework\TestCase;
use Wpm\Manifest\SiteUrl;

final class SiteUrlTest extends TestCase
{
    public function testNormalizesValidSiteUrls(): void
    {
        self::assertSame('https://www.example.com', SiteUrl::normalize(' https://www.example.com/ '));
        self::assertSame('https://example.com/wordpress', SiteUrl::normalize('https://example.com/wordpress/'));
        self::assertSame('http://localhost:8080', SiteUrl::normalize('http://localhost:8080/'));
        self::assertSame('https://[2001:db8::1]:8443', SiteUrl::normalize('https://[2001:db8::1]:8443/'));
    }

    public function testRejectsInvalidSiteUrls(): void
    {
        foreach ([
            '',
            'www.example.com',
            'ftp://www.example.com',
            'https://',
            'https://example.com?preview=1',
            'https://example.com#fragment',
            'https://user:pass@example.com',
            'https://example .com',
            'https://-invalid.example',
            'https://example.com:70000',
        ] as $siteurl) {
            try {
                SiteUrl::normalize($siteurl);
                self::fail(sprintf('Expected "%s" to be rejected.', $siteurl));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}