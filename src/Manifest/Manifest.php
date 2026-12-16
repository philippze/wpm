<?php

declare(strict_types=1);

namespace Wpm\Manifest;

final class Manifest
{
    public function __construct(
        public readonly string $core,
        public readonly array $plugins,
        public readonly array $themes,
        public readonly ?Production $production = null
    ) {
    }

    public static function fromArray(array $data): self
    {
        if (array_key_exists('siteurl', $data)) {
            throw new \InvalidArgumentException('The top-level siteurl field is no longer supported; move it to production.siteurl.');
        }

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

        if (array_key_exists('production', $data) && !is_array($data['production'])) {
            throw new \InvalidArgumentException('The production section must be an object.');
        }

        $production = array_key_exists('production', $data) ? Production::fromArray($data['production']) : null;

        return new self($data['core'], $data['plugins'], $data['themes'], $production);
    }

    public function toJson(): string
    {
        $manifest = [
            'core' => $this->core,
            'plugins' => $this->plugins === [] ? (object) [] : $this->plugins,
            'themes' => $this->themes === [] ? (object) [] : $this->themes,
        ];
        if ($this->production !== null && !$this->production->isEmpty()) {
            $manifest = ['production' => $this->production->toArray()] + $manifest;
        }

        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    public function withCore(string $core): self
    {
        return new self($core, $this->plugins, $this->themes, $this->production);
    }

    public function withPackages(string $section, array $packages): self
    {
        return match ($section) {
            'plugins' => new self($this->core, $packages, $this->themes, $this->production),
            'themes' => new self($this->core, $this->plugins, $packages, $this->production),
            default => throw new \InvalidArgumentException(sprintf('Unknown manifest package section "%s".', $section)),
        };
    }
}