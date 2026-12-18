<?php

declare(strict_types=1);

namespace Wpm\Lock;

final class LockFile
{
    private const FILENAME = 'wpackage-lock.json';
    public const SOURCE_FILES = 'files';

    public function __construct(private readonly string $projectDir)
    {
    }

    public function getPath(): string
    {
        return rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::FILENAME;
    }

    public function read(): array
    {
        $path = $this->getPath();
        if (!is_file($path)) {
            return ['core' => null, 'plugins' => [], 'themes' => []];
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException(sprintf('Could not read %s.', $path));
        }

        try {
            $lock = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException(sprintf('Invalid %s: %s', self::FILENAME, $exception->getMessage()), 0, $exception);
        }

        if (!is_array($lock)) {
            throw new \RuntimeException(sprintf('Invalid %s: expected a JSON object.', self::FILENAME));
        }

        $lock['core'] ??= null;
        $lock['plugins'] ??= [];
        $lock['themes'] ??= [];

        return $lock;
    }

    public function write(array $lock): void
    {
        $lock['core'] ??= null;
        $lock['plugins'] ??= [];
        $lock['themes'] ??= [];
        $lock['plugins'] = $lock['plugins'] === [] ? (object) [] : $lock['plugins'];
        $lock['themes'] = $lock['themes'] === [] ? (object) [] : $lock['themes'];
        if (isset($lock['removed']) && is_array($lock['removed'])) {
            foreach (['plugins', 'themes'] as $section) {
                $lock['removed'][$section] ??= [];
                $lock['removed'][$section] = $lock['removed'][$section] === []
                    ? (object) []
                    : $lock['removed'][$section];
            }
        }

        $contents = json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($this->getPath(), $contents, LOCK_EX) !== strlen($contents)) {
            throw new \RuntimeException(sprintf('Could not write %s.', $this->getPath()));
        }
    }

    public function updateCore(string $package, string $version): void
    {
        $lock = $this->read();
        $lock['core'] = ['package' => $package, 'version' => $version];
        $this->write($lock);
    }

    public function updatePackage(string $section, string $name, array $entry): void
    {
        if (!in_array($section, ['plugins', 'themes'], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported lock section "%s".', $section));
        }

        $lock = $this->read();
        $lock[$section][$name] = $entry;
        unset($lock['removed'][$section][$name]);
        ksort($lock[$section]);
        $this->write($lock);
    }

    public function removePackage(string $section, string $name, array $tombstone): void
    {
        if (!in_array($section, ['plugins', 'themes'], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported lock section "%s".', $section));
        }

        $lock = $this->read();
        unset($lock[$section][$name]);
        $lock['removed'] ??= ['plugins' => [], 'themes' => []];
        $lock['removed'][$section][$name] = $tombstone;
        ksort($lock[$section]);
        ksort($lock['removed'][$section]);
        $this->write($lock);
    }

    public function tombstones(): array
    {
        $lock = $this->read();
        $removed = $lock['removed'] ?? [];

        return [
            'plugins' => is_array($removed['plugins'] ?? null) ? $removed['plugins'] : [],
            'themes' => is_array($removed['themes'] ?? null) ? $removed['themes'] : [],
        ];
    }

    public static function isFilesSource(mixed $entry): bool
    {
        return is_array($entry) && in_array($entry['source'] ?? null, [self::SOURCE_FILES, 'zip'], true);
    }
}