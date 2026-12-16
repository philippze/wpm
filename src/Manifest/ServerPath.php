<?php

declare(strict_types=1);

namespace Wpm\Manifest;

final class ServerPath
{
    public static function normalize(string $path): string
    {
        $path = trim($path);
        if ($path === '' || !str_starts_with($path, '/') || str_ends_with($path, '/') || preg_match('/[\x00-\x20\x7f~]/', $path) === 1) {
            throw new \InvalidArgumentException('The production Composer path must be an absolute file path without whitespace or ~.');
        }

        return $path;
    }
}