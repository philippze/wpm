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

    public function hash(string $directory): string
    {
        $files = '';
        foreach ($this->collect($directory) as $path => $checksum) {
            $files .= $path . "\t" . $checksum . "\n";
        }

        return 'sha256:' . hash('sha256', $files);
    }
}