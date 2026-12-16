<?php

declare(strict_types=1);

namespace Wpm\Manifest;

final class Production
{
    public readonly ?string $siteurl;

    public readonly ?string $ssh;

    public readonly ?string $composer;

    public function __construct(?string $siteurl = null, ?string $ssh = null, ?string $composer = null)
    {
        $this->siteurl = $siteurl === null ? null : SiteUrl::normalize($siteurl);
        $this->ssh = $ssh === null ? null : SshLocation::normalize($ssh);
        $this->composer = $composer === null ? null : ServerPath::normalize($composer);
    }

    public static function fromArray(array $data): self
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, ['siteurl', 'ssh', 'composer'], true)) {
                throw new \InvalidArgumentException(sprintf('Unknown production configuration key "%s".', $key));
            }
        }

        foreach (['siteurl', 'ssh', 'composer'] as $key) {
            if (array_key_exists($key, $data) && !is_string($data[$key])) {
                throw new \InvalidArgumentException(sprintf('The production.%s value must be a string.', $key));
            }
        }

        return new self($data['siteurl'] ?? null, $data['ssh'] ?? null, $data['composer'] ?? null);
    }

    public function toArray(): array
    {
        $configuration = [];
        foreach (['siteurl', 'ssh', 'composer'] as $key) {
            if ($this->$key !== null) {
                $configuration[$key] = $this->$key;
            }
        }

        return $configuration;
    }

    public function isEmpty(): bool
    {
        return $this->siteurl === null && $this->ssh === null && $this->composer === null;
    }
}