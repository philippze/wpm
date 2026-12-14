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
}