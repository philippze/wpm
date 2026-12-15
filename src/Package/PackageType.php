<?php

declare(strict_types=1);

namespace Wpm\Package;

enum PackageType: string
{
    case Plugin = 'plugin';
    case Theme = 'theme';

    public function composerNamespace(): string
    {
        return match ($this) {
            self::Plugin => 'wp-plugin',
            self::Theme => 'wp-theme',
        };
    }

    public function composerType(): string
    {
        return match ($this) {
            self::Plugin => 'wordpress-plugin',
            self::Theme => 'wordpress-theme',
        };
    }

    public function manifestSection(): string
    {
        return match ($this) {
            self::Plugin => 'plugins',
            self::Theme => 'themes',
        };
    }

    public function contentDirectory(): string
    {
        return match ($this) {
            self::Plugin => 'plugins',
            self::Theme => 'themes',
        };
    }
}