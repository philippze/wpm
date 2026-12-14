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

    public static function fromArray(array $data): self
    {
        if (!isset($data['core']) || !is_string($data['core'])) {
            throw new \InvalidArgumentException('The core version constraint must be a string.');
        }

        foreach (['plugins', 'themes'] as $section) {
            if (!isset($data[$section]) || !is_array($data[$section])) {
                throw new \InvalidArgumentException(sprintf('The %s section must be an object.', $section));
            }

            foreach ($data[$section] as $name => $constraint) {
                if (!is_string($name) || !is_string($constraint)) {
                    throw new \InvalidArgumentException(sprintf('Every %s entry must map a package name to a string constraint.', $section));
                }
            }
        }

        return new self($data['core'], $data['plugins'], $data['themes']);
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