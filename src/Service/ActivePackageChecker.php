<?php

declare(strict_types=1);

namespace Wpm\Service;

use Wpm\Infrastructure\WpCli;
use Wpm\Package\PackageType;

final class ActivePackageChecker
{
    public function __construct(private readonly string $projectDir)
    {
    }

    public function activeNames(PackageType $type): ?array
    {
        $arguments = $type === PackageType::Plugin
            ? ['plugin', 'list', '--fields=name,status', '--format=json', '--skip-plugins', '--skip-themes']
            : ['theme', 'list', '--fields=name,status', '--format=json', '--skip-plugins', '--skip-themes'];

        try {
            $result = (new WpCli($this->projectDir))->capture($arguments);
        } catch (\Throwable) {
            return null;
        }

        if ($result === null || $result[0] !== 0) {
            return null;
        }

        try {
            $packages = json_decode($result[1], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($packages)) {
            return null;
        }

        $active = [];
        foreach ($packages as $package) {
            if (!is_array($package) || !is_string($package['name'] ?? null) || !is_string($package['status'] ?? null)) {
                continue;
            }

            $isActive = $type === PackageType::Plugin
                ? in_array($package['status'], ['active', 'active-network'], true)
                : in_array($package['status'], ['active', 'parent'], true);
            if ($isActive) {
                $active[] = $package['name'];
            }
        }

        return $active;
    }
}