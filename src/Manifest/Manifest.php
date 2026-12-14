<?php

declare(strict_types=1);

namespace Wpm\Manifest;

final class Manifest
{
    public function __construct(
        public readonly string $core,
        public readonly array $plugins,
        public readonly array $themes
    ) {
    }

    public function toJson(): string
    {
        $manifest = [
            'core' => $this->core,
            'plugins' => $this->plugins === [] ? (object) [] : $this->plugins,
            'themes' => $this->themes === [] ? (object) [] : $this->themes,
        ];

        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }
}