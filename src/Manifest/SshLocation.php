<?php

declare(strict_types=1);

namespace Wpm\Manifest;

final class SshLocation
{
    public static function normalize(string $location): string
    {
        $location = trim($location);
        if (
            preg_match('/^(?:[A-Za-z0-9._-]+@)?[A-Za-z0-9][A-Za-z0-9._-]*:(\/[^\s~]*)$/D', $location, $matches) !== 1
        ) {
            throw new \InvalidArgumentException('The production SSH location must use [user@]host:/absolute/path without ports, whitespace, or ~.');
        }

        $path = rtrim($matches[1], '/');

        return substr($location, 0, strlen($location) - strlen($matches[1])) . ($path === '' ? '/' : $path);
    }
}