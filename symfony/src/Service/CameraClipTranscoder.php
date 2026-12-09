<?php

namespace App\Service;

use App\Entity\CameraEvent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;

/**
 * Turns the MP4 uploaded by a camera node into the small WebM kept server side.
 *
 * The conversion runs in the `async` Messenger worker, never in the request that
 * uploads the clip: the phone gets its 204 immediately. Once the WebM exists the
 * MP4 is deleted — the node keeps its own copy — so the media volume holds one
 * compressed file per incident instead of the 1 Mb/s original.
 */
class CameraClipTranscoder
{
    /**
     * Renditions are 360p VP9: a 10 s clip lands around 100-300 KB instead of
     * ~1.2 MB. Detected motion is all the screen needs to show.
     */
    private const VIDEO_FILTER = 'scale=-2:360';
    private const CRF = 40;
    private const FRAME_RATE = 12;
    private const TIMEOUT_SECONDS = 300;
    private const ERROR_EXCERPT = 400;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CameraMediaStorage $storage,
        private readonly string $cameraFfmpegBinary,
    ) {
    }

    /**
     * Converts the clip of [event] and stores its path, then drops the MP4.
     *
     * Does nothing when the event carries no clip anymore (retention ran, or a
     * previous attempt already converted it).
     *
     * @throws ClipTranscodeException when ffmpeg fails; the MP4 is left in place
     */
    public function transcode(CameraEvent $event): void
    {
        $source = $this->storage->absolutePath($event->getClipPath());
        if ($source === null || !is_file($source)) {
            return;
        }

        $relative = $this->storage->webmPath($event);
        $target = $this->storage->absolutePath($relative, createDirectory: true)
            ?? throw new ClipTranscodeException('Répertoire média inaccessible.');

        try {
            $this->run($source, $target);
        } catch (ClipTranscodeException $exception) {
            // Never leave a truncated WebM behind: the next attempt starts clean.
            $this->storage->delete($relative);

            throw $exception;
        }

        $event->setWebmPath($relative)->setWebmBytes((int) @filesize($target));
        $this->storage->delete($event->getClipPath());
        $event->setClipPath(null);
        $this->entityManager->flush();
    }

    private function run(string $source, string $target): void
    {
        $process = new Process([
            $this->cameraFfmpegBinary,
            '-nostdin',
            '-y',
            '-i',
            $source,
            '-c:v',
            'libvpx-vp9',
            '-b:v',
            '0',
            '-crf',
            (string) self::CRF,
            '-vf',
            self::VIDEO_FILTER,
            '-r',
            (string) self::FRAME_RATE,
            '-an',
            '-deadline',
            'good',
            '-cpu-used',
            '4',
            '-row-mt',
            '1',
            '-f',
            'webm',
            $target,
        ]);
        $process->setTimeout(self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (ProcessRuntimeException $exception) {
            // Missing binary or killed process: both mean "try again later".
            throw new ClipTranscodeException('ffmpeg indisponible : '.$exception->getMessage(), 0, $exception);
        }

        if (!$process->isSuccessful()) {
            throw new ClipTranscodeException(sprintf(
                'ffmpeg a échoué (code %s) : %s',
                (string) $process->getExitCode(),
                $this->excerpt($process->getErrorOutput()),
            ));
        }
    }

    private function excerpt(string $output): string
    {
        $trimmed = trim($output);
        if ($trimmed === '') {
            return '(aucune sortie)';
        }

        return mb_substr($trimmed, -self::ERROR_EXCERPT);
    }
}
