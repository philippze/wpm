<?php

declare(strict_types=1);

namespace Wpm\Infrastructure;

final class ZipExtractor
{
    public function extract(string $archivePath): array
    {
        if (!is_file($archivePath) || !is_readable($archivePath)) {
            throw new \RuntimeException(sprintf('ZIP archive %s does not exist or is not readable.', $archivePath));
        }

        $archive = new \ZipArchive();
        if ($archive->open($archivePath) !== true) {
            throw new \RuntimeException(sprintf('%s is not a valid ZIP archive.', $archivePath));
        }

        $temporaryDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'wpm-zip-' . bin2hex(random_bytes(12));
        if (!mkdir($temporaryDirectory, 0700)) {
            $archive->close();
            throw new \RuntimeException(sprintf('Could not create temporary directory %s.', $temporaryDirectory));
        }

        try {
            $entries = [];
            $topLevelDirectories = [];
            for ($index = 0; $index < $archive->numFiles; ++$index) {
                $entryName = $archive->getNameIndex($index);
                if ($entryName === false) {
                    throw new \RuntimeException('Could not read a ZIP archive entry name.');
                }

                $isDirectory = str_ends_with($entryName, '/') || $this->isDirectory($archive, $index);
                $normalizedName = $this->normalizeEntryName($entryName);
                if ($normalizedName === '') {
                    continue;
                }

                $parts = explode('/', $normalizedName);
                if ($parts[0] === '__MACOSX') {
                    continue;
                }

                if (count($parts) < 2 && !$isDirectory) {
                    throw new \RuntimeException('The ZIP archive must contain one top-level package directory.');
                }

                $topLevelDirectories[$parts[0]] = true;
                if ($this->isSymbolicLink($archive, $index)) {
                    throw new \RuntimeException(sprintf('The ZIP archive contains a symbolic link: %s.', $entryName));
                }

                if (array_key_exists($normalizedName, $entries)) {
                    throw new \RuntimeException(sprintf('The ZIP archive contains a duplicate path: %s.', $normalizedName));
                }

                $entries[$normalizedName] = [
                    'index' => $index,
                    'directory' => $isDirectory,
                ];
            }

            if (count($topLevelDirectories) !== 1) {
                throw new \RuntimeException('The ZIP archive must contain exactly one top-level package directory.');
            }

            $packageName = (string) array_key_first($topLevelDirectories);
            foreach ($entries as $relativePath => $entry) {
                $destination = $temporaryDirectory . DIRECTORY_SEPARATOR
                    . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
                if ($entry['directory']) {
                    if (!is_dir($destination) && !mkdir($destination, 0755, true) && !is_dir($destination)) {
                        throw new \RuntimeException(sprintf('Could not create extracted directory %s.', $destination));
                    }
                    continue;
                }

                $parentDirectory = dirname($destination);
                if (!is_dir($parentDirectory) && !mkdir($parentDirectory, 0755, true) && !is_dir($parentDirectory)) {
                    throw new \RuntimeException(sprintf('Could not create extracted directory %s.', $parentDirectory));
                }

                $input = $archive->getStream($archive->getNameIndex($entry['index']));
                if ($input === false) {
                    throw new \RuntimeException(sprintf('Could not read ZIP archive entry %s.', $relativePath));
                }
                $output = @fopen($destination, 'xb');
                if ($output === false) {
                    fclose($input);
                    throw new \RuntimeException(sprintf('Could not create extracted file %s.', $destination));
                }

                try {
                    if (stream_copy_to_stream($input, $output) === false) {
                        throw new \RuntimeException(sprintf('Could not extract ZIP archive entry %s.', $relativePath));
                    }
                } finally {
                    fclose($input);
                    fclose($output);
                }
            }

            return [
                'temporaryDirectory' => $temporaryDirectory,
                'packageName' => $packageName,
                'packageDirectory' => $temporaryDirectory . DIRECTORY_SEPARATOR . $packageName,
            ];
        } catch (\Throwable $exception) {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($temporaryDirectory);
            throw $exception;
        } finally {
            $archive->close();
        }
    }

    private function normalizeEntryName(string $entryName): string
    {
        if ($entryName === '') {
            return '';
        }

        if (str_contains($entryName, "\0")) {
            throw new \RuntimeException('The ZIP archive contains an unsafe path.');
        }

        $entryName = str_replace('\\', '/', $entryName);
        if (str_starts_with($entryName, '/') || preg_match('/^[A-Za-z]:/', $entryName) === 1) {
            throw new \RuntimeException(sprintf('The ZIP archive contains an unsafe path: %s.', $entryName));
        }

        $parts = explode('/', rtrim($entryName, '/'));
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new \RuntimeException(sprintf('The ZIP archive contains an unsafe path: %s.', $entryName));
            }
        }

        return implode('/', $parts);
    }

    private function isSymbolicLink(\ZipArchive $archive, int $index): bool
    {
        if (!$archive->getExternalAttributesIndex($index, $operatingSystem, $attributes)) {
            return false;
        }

        if ($operatingSystem !== \ZipArchive::OPSYS_UNIX) {
            return false;
        }

        return (($attributes >> 16) & 0170000) === 0120000;
    }

    private function isDirectory(\ZipArchive $archive, int $index): bool
    {
        if (!$archive->getExternalAttributesIndex($index, $operatingSystem, $attributes)) {
            return false;
        }

        return $operatingSystem === \ZipArchive::OPSYS_UNIX
            && (($attributes >> 16) & 0170000) === 0040000;
    }
}