<?php

declare(strict_types=1);

namespace Wpm\Infrastructure;

final class FileChecksums
{
    public function collect(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $checksums = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                continue;
            }

            $relativePath = substr($entry->getPathname(), strlen(rtrim($directory, DIRECTORY_SEPARATOR)) + 1);
            if ($relativePath === '.gitignore') {
                continue;
            }

            if ($entry->isLink()) {
                $checksums[$relativePath] = 'link:' . readlink($entry->getPathname());
                continue;
            }

            if (!$entry->isFile()) {
                continue;
            }

            $checksum = hash_file('sha256', $entry->getPathname());
            if ($checksum === false) {
                throw new \RuntimeException(sprintf('Could not calculate checksum for %s.', $entry->getPathname()));
            }
            $checksums[$relativePath] = $checksum;
        }

        ksort($checksums);

        return $checksums;
    }

    public function differences(array $expected, array $actual): array
    {
        $modified = [];
        $missing = [];
        $added = [];

        foreach ($expected as $path => $checksum) {
            if (!array_key_exists($path, $actual)) {
                $missing[] = $path;
            } elseif ($actual[$path] !== $checksum) {
                $modified[] = $path;
            }
        }

        foreach ($actual as $path => $_checksum) {
            if (!array_key_exists($path, $expected)) {
                $added[] = $path;
            }
        }

        sort($modified);
        sort($missing);
        sort($added);

        return ['modified' => $modified, 'missing' => $missing, 'added' => $added];
    }
}