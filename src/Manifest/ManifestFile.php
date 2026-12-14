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
}