<?php

declare(strict_types=1);

namespace Wpm\Service;

use Symfony\Component\Filesystem\Filesystem;

final class MaintenanceMode
{
    public function __construct(private readonly Filesystem $filesystem = new Filesystem())
    {
    }

    public function run(string $webDir, bool $enabled, callable $operation): mixed
    {
        $this->filesystem->mkdir($webDir);
        $maintenanceFile = rtrim($webDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.maintenance';
        $created = false;

        try {
            if ($enabled && !file_exists($maintenanceFile) && !is_link($maintenanceFile)) {
                $contents = '<?php $upgrading = ' . time() . "; ?>\n";
                $stream = @fopen($maintenanceFile, 'x');
                if ($stream === false) {
                    throw new \RuntimeException(sprintf('Could not create %s.', $maintenanceFile));
                }
                $created = true;

                try {
                    if (fwrite($stream, $contents) !== strlen($contents)) {
                        throw new \RuntimeException(sprintf('Could not write %s.', $maintenanceFile));
                    }
                } finally {
                    fclose($stream);
                }
            }

            return $operation();
        } finally {
            if ($created && is_file($maintenanceFile)) {
                @unlink($maintenanceFile);
            }
        }
    }
}