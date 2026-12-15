<?php

declare(strict_types=1);

namespace Wpm\Manifest;

final class Manifest
{
    public readonly ?string $siteurl;

    public function __construct(
        public readonly string $core,
        public readonly array $plugins,
        public readonly array $themes,
        ?string $siteurl = null
    ) {
        $this->siteurl = $siteurl === null ? null : SiteUrl::normalize($siteurl);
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

        if (array_key_exists('siteurl', $data) && !is_string($data['siteurl'])) {
            throw new \InvalidArgumentException('The siteurl must be a string.');
        }

        return new self($data['core'], $data['plugins'], $data['themes'], $data['siteurl'] ?? null);
    }

    public function toJson(): string
    {
        $manifest = [
            'core' => $this->core,
            'plugins' => $this->plugins === [] ? (object) [] : $this->plugins,
            'themes' => $this->themes === [] ? (object) [] : $this->themes,
        ];
        if ($this->siteurl !== null) {
            $manifest = ['siteurl' => $this->siteurl] + $manifest;
        }

        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    public function withCore(string $core): self
    {
        return new self($core, $this->plugins, $this->themes, $this->siteurl);
    }

    public function withPackages(string $section, array $packages): self
    {
        return match ($section) {
            'plugins' => new self($this->core, $packages, $this->themes, $this->siteurl),
            'themes' => new self($this->core, $this->plugins, $packages, $this->siteurl),
            default => throw new \InvalidArgumentException(sprintf('Unknown manifest package section "%s".', $section)),
        };
    }
}