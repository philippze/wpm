<?php

declare(strict_types=1);

namespace Wpm\Tests\Unit\Manifest;

use PHPUnit\Framework\TestCase;
use Wpm\Manifest\Manifest;
use Wpm\Manifest\Production;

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

    public function testSerializesProductionBeforeOtherFieldsAndPreservesItInWithers(): void
    {
        $production = new Production('https://www.example.com/', 'deploy@example.com:/var/www/site/', '/usr/local/bin/composer');
        $manifest = new Manifest('^6.9', ['akismet' => '^5.3'], [], $production);

        self::assertSame(
            "{\n    \"production\": {\n        \"siteurl\": \"https://www.example.com\",\n        \"ssh\": \"deploy@example.com:/var/www/site\",\n        \"composer\": \"/usr/local/bin/composer\"\n    },\n    \"core\": \"^6.9\",\n    \"plugins\": {\n        \"akismet\": \"^5.3\"\n    },\n    \"themes\": {}\n}\n",
            $manifest->toJson()
        );
        self::assertSame($production, $manifest->withCore('^7.0')->production);
        self::assertSame($production, $manifest->withPackages('themes', ['my-theme' => '*'])->production);
    }

    public function testFromArrayValidatesProductionConfiguration(): void
    {
        $manifest = Manifest::fromArray([
            'core' => '*',
            'plugins' => [],
            'themes' => [],
            'production' => [
                'siteurl' => 'https://www.example.com/',
                'ssh' => 'deploy@example.com:/var/www/site/',
                'composer' => '/usr/local/bin/composer',
            ],
        ]);

        self::assertSame('https://www.example.com', $manifest->production?->siteurl);
        self::assertSame('deploy@example.com:/var/www/site', $manifest->production?->ssh);
        self::assertSame('/usr/local/bin/composer', $manifest->production?->composer);

        $this->expectException(\InvalidArgumentException::class);
        Manifest::fromArray([
            'core' => '*',
            'plugins' => [],
            'themes' => [],
            'production' => ['unknown' => 'value'],
        ]);
    }

    public function testRejectsLegacyTopLevelSiteUrl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('move it to production.siteurl');

        Manifest::fromArray([
            'siteurl' => 'https://www.example.com',
            'core' => '*',
            'plugins' => [],
            'themes' => [],
        ]);
    }
}