<?php

declare(strict_types=1);

namespace Wpm\Environment;

final class WordPressDetector
{
    public function __construct(private readonly string $projectDir)
    {
    }

    public function detectVersion(?string $wordpressDir = null): ?string
    {
        $wordpressDir ??= rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'web';
        $versionFile = rtrim($wordpressDir, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'wp-includes'
            . DIRECTORY_SEPARATOR . 'version.php';
        $contents = @file_get_contents($versionFile);

        if ($contents === false || !preg_match(
            '~^[ \t]*\$wp_version\s*=\s*([\'"])([0-9]+(?:\.[0-9]+){1,2}(?:[-+][0-9A-Za-z.-]+)?)\1\s*;~m',
            $contents,
            $matches
        )) {
            return null;
        }

        return $matches[2];
    }

    public function suggestConstraint(): string
    {
        $version = $this->detectVersion();
        if ($version === null) {
            return '*';
        }

        preg_match('~^([0-9]+\.[0-9]+)~', $version, $matches);

        return '^' . $matches[1];
    }
}