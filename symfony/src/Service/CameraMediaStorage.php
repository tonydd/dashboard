<?php

namespace App\Service;

use App\Entity\CameraEvent;

/**
 * Snapshot and clip files of a camera event.
 *
 * Layout: `<root>/Y/m/d/<eventId>-snapshot.jpg`, `…-clip.mp4` (the file uploaded
 * by the node) and `…-clip.webm` (the compressed rendition kept for good). Paths
 * stored in `camera_event` are relative to the root, so the volume can be moved
 * or restored without touching the database.
 */
class CameraMediaStorage
{
    private const SNAPSHOT_SUFFIX = '-snapshot.jpg';
    private const CLIP_SUFFIX = '-clip.mp4';
    private const WEBM_SUFFIX = '-clip.webm';

    public function __construct(
        private readonly string $cameraMediaPath,
        private readonly int $cameraMediaFullPercent = 95,
    ) {
    }

    public function storeSnapshot(CameraEvent $event, string $jpeg): string
    {
        $relative = $this->relativePath($event, self::SNAPSHOT_SUFFIX);
        $absolute = $this->absolutePath($relative, createDirectory: true)
            ?? throw new \RuntimeException('Répertoire média inaccessible.');
        if (file_put_contents($absolute, $jpeg) === false) {
            throw new \RuntimeException('Écriture du cliché impossible.');
        }

        return $relative;
    }

    /**
     * Streams the request body to disk so a clip never sits in memory.
     *
     * @param resource $stream
     *
     * @return array{path: string, bytes: int}
     */
    public function storeClip(CameraEvent $event, $stream, int $maxBytes): array
    {
        $relative = $this->clipPath($event);
        $absolute = $this->absolutePath($relative, createDirectory: true)
            ?? throw new \RuntimeException('Répertoire média inaccessible.');
        $target = fopen($absolute, 'wb');
        if ($target === false) {
            throw new \RuntimeException('Écriture du clip impossible.');
        }

        $bytes = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new \RuntimeException('Lecture du corps de requête impossible.');
                }
                if ($chunk === '') {
                    continue;
                }
                $bytes += strlen($chunk);
                if ($bytes > $maxBytes) {
                    throw new MediaTooLargeException(sprintf('Clip trop volumineux (> %d octets).', $maxBytes));
                }
                fwrite($target, $chunk);
            }
        } catch (\Throwable $exception) {
            fclose($target);
            @unlink($absolute);

            throw $exception;
        }
        fclose($target);

        return ['path' => $relative, 'bytes' => $bytes];
    }

    /** Relative path of the MP4 uploaded by the node, whether or not it exists yet. */
    public function clipPath(CameraEvent $event): string
    {
        return $this->relativePath($event, self::CLIP_SUFFIX);
    }

    /** Relative path of the WebM rendition, whether or not it exists yet. */
    public function webmPath(CameraEvent $event): string
    {
        return $this->relativePath($event, self::WEBM_SUFFIX);
    }

    /** Absolute path of a stored file, null when the relative path escapes the root. */
    public function absolutePath(?string $relative, bool $createDirectory = false): ?string
    {
        if ($relative === null || $relative === '' || str_contains($relative, '..')) {
            return null;
        }
        $root = rtrim($this->cameraMediaPath, '/');
        $absolute = $root.'/'.ltrim($relative, '/');
        if ($createDirectory) {
            $directory = \dirname($absolute);
            if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
                return null;
            }
        }

        return $absolute;
    }

    public function delete(?string $relative): void
    {
        $absolute = $this->absolutePath($relative);
        if ($absolute !== null && is_file($absolute)) {
            @unlink($absolute);
        }
    }

    private function relativePath(CameraEvent $event, string $suffix): string
    {
        return $event->getDetectedAt()->format('Y/m/d').'/'.$event->getId().$suffix;
    }

    /** Free bytes of the filesystem hosting the media root, null if unknown. */
    public function freeSpaceBytes(): ?int
    {
        $free = @disk_free_space($this->cameraMediaPath);

        return $free === false ? null : (int) $free;
    }

    /** Total bytes of the filesystem hosting the media root, null if unknown. */
    public function totalBytes(): ?int
    {
        $total = @disk_total_space($this->cameraMediaPath);

        return $total === false ? null : (int) $total;
    }

    /** Sum of the sizes of every file under the media root, 0 when absent. */
    public function usedBytes(): int
    {
        $used = 0;
        foreach ($this->scanFiles() as $size) {
            $used += $size;
        }

        return $used;
    }

    /**
     * Every file under the media root, as relative path => size in bytes.
     *
     * @return \Generator<string, int>
     */
    public function scanFiles(): \Generator
    {
        if (!is_dir($this->cameraMediaPath)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->cameraMediaPath, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $root = rtrim($this->cameraMediaPath, '/').'/';
            $relative = str_replace('\\', '/', substr($file->getPathname(), \strlen($root)));

            yield $relative => (int) @filesize($file->getPathname());
        }
    }

    /** True when the filesystem hosting the media root is nearly full. */
    public function isNearlyFull(): bool
    {
        $total = $this->totalBytes();
        $free = $this->freeSpaceBytes();
        if ($total === null || $free === null || $total <= 0) {
            return false;
        }

        return (int) round(100 * (1 - $free / $total)) >= $this->cameraMediaFullPercent;
    }
}
