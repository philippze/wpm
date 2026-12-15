<?php

declare(strict_types=1);

namespace Wpm\Environment;

use Wpm\Package\PackageType;

final class PackageVersionReader
{
    public function read(PackageType $type, string $packageDir): ?string
    {
        if ($type === PackageType::Theme) {
            return $this->readHeader($packageDir . DIRECTORY_SEPARATOR . 'style.css', 'Version', 'Theme Name');
        }

        foreach (new \FilesystemIterator($packageDir, \FilesystemIterator::SKIP_DOTS) as $entry) {
            if (!$entry->isFile() || strtolower($entry->getExtension()) !== 'php') {
                continue;
            }

            $version = $this->readHeader($entry->getPathname(), 'Version', 'Plugin Name');
            if ($version !== null) {
                return $version;
            }
        }

        return null;
    }

    private function readHeader(string $path, string $header, ?string $requiredHeader = null): ?string
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            return null;
        }

        $contents = substr($contents, 0, 8192);
        if ($requiredHeader !== null && preg_match('/^\s*\*?\s*' . preg_quote($requiredHeader, '/') . '\s*:\s*.+$/mi', $contents) !== 1) {
            return null;
        }

        if (preg_match('/^\s*\*?\s*' . preg_quote($header, '/') . '\s*:\s*(.+?)\s*$/mi', $contents, $matches) !== 1) {
            return null;
        }

        return trim($matches[1]);
    }
}