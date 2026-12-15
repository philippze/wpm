<?php

declare(strict_types=1);

namespace Wpm\Tests\Unit\Manifest;

use PHPUnit\Framework\TestCase;
use Wpm\Manifest\Manifest;

final class ManifestTest extends TestCase
{
    public function testSerializesEmptyPackageSectionsAsObjects(): void
    {
        $manifest = new Manifest('*', [], []);

        self::assertSame(
            "{\n    \"core\": \"*\",\n    \"plugins\": {},\n    \"themes\": {}\n}\n",
            $manifest->toJson()
        );
    }

    public function testSerializesPackageNamesAndConstraints(): void
    {
        $manifest = new Manifest('^6.9', ['akismet' => '^5.3'], ['my-theme' => '~1.2']);

        self::assertSame(
            "{\n    \"core\": \"^6.9\",\n    \"plugins\": {\n        \"akismet\": \"^5.3\"\n    },\n    \"themes\": {\n        \"my-theme\": \"~1.2\"\n    }\n}\n",
            $manifest->toJson()
        );
    }

    public function testSerializesSiteUrlBeforeOtherFieldsAndPreservesItInWithers(): void
    {
        $manifest = new Manifest('^6.9', ['akismet' => '^5.3'], [], 'https://www.example.com/');

        self::assertSame(
            "{\n    \"siteurl\": \"https://www.example.com\",\n    \"core\": \"^6.9\",\n    \"plugins\": {\n        \"akismet\": \"^5.3\"\n    },\n    \"themes\": {}\n}\n",
            $manifest->toJson()
        );
        self::assertSame('https://www.example.com', $manifest->withCore('^7.0')->siteurl);
        self::assertSame('https://www.example.com', $manifest->withPackages('themes', ['my-theme' => '*'])->siteurl);
    }

    public function testFromArrayValidatesSiteUrl(): void
    {
        $manifest = Manifest::fromArray([
            'core' => '*',
            'plugins' => [],
            'themes' => [],
            'siteurl' => 'https://www.example.com/',
        ]);

        self::assertSame('https://www.example.com', $manifest->siteurl);

        $this->expectException(\InvalidArgumentException::class);
        Manifest::fromArray([
            'core' => '*',
            'plugins' => [],
            'themes' => [],
            'siteurl' => 'ftp://www.example.com',
        ]);
    }
}