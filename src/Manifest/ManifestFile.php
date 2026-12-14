<?php

declare(strict_types=1);

namespace Wpm\Manifest;

final class ManifestFile
{
    private const FILENAME = 'wpackage.json';

    public function __construct(private readonly string $projectDir)
    {
    }

    public function exists(): bool
    {
        return file_exists($this->getPath());
    }

    public function getPath(): string
    {
        return rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::FILENAME;
    }

    public function read(): Manifest
    {
        $contents = @file_get_contents($this->getPath());
        if ($contents === false) {
            throw new \RuntimeException(sprintf('Could not read %s.', $this->getPath()));
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                throw new \InvalidArgumentException('The manifest must contain a JSON object.');
            }

            return Manifest::fromArray($data);
        } catch (\Throwable $exception) {
            throw new \RuntimeException(sprintf('Invalid %s: %s', self::FILENAME, $exception->getMessage()), 0, $exception);
        }
    }

    public function write(Manifest $manifest): void
    {
        $path = $this->getPath();
        $stream = @fopen($path, 'x');
        if ($stream === false) {
            throw new \RuntimeException(sprintf('Could not create %s.', $path));
        }

        try {
            $contents = $manifest->toJson();
            if (fwrite($stream, $contents) !== strlen($contents)) {
                throw new \RuntimeException(sprintf('Could not write %s.', $path));
            }
        } catch (\Throwable $exception) {
            fclose($stream);
            @unlink($path);

            if ($exception instanceof \RuntimeException) {
                throw $exception;
            }

            throw new \RuntimeException(sprintf('Could not write %s.', $path), 0, $exception);
        }

        fclose($stream);
    }

    public function save(Manifest $manifest): void
    {
        $path = $this->getPath();
        $contents = $manifest->toJson();
        if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
            throw new \RuntimeException(sprintf('Could not write %s.', $path));
        }
    }
}