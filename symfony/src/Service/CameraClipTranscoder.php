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

    /**
     * Frame rate used when the clip itself cannot be measured. Node clips carry
     * the real one in their frame count, so this is only a last resort.
     */
    private const DEFAULT_FRAME_RATE = 12;
    private const MIN_FRAME_RATE = 5;
    private const MAX_FRAME_RATE = 30;
    private const TIMEOUT_SECONDS = 300;
    private const ERROR_EXCERPT = 400;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CameraMediaStorage $storage,
        private readonly string $cameraFfmpegBinary,
        private readonly string $cameraFfprobeBinary,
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
            $this->run($source, $target, $event->getClipDurationMs());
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

    private function run(string $source, string $target, ?int $durationMillis): void
    {
        $rate = $this->frameRate($source, $durationMillis);
        $process = new Process([
            $this->cameraFfmpegBinary,
            '-nostdin',
            '-y',
            // Node clips ship a broken timeline: their edit list hides all but a
            // handful of frames, and the samples are a thousand times too short.
            // Both are ignored, and the timeline is rebuilt from the frame order
            // below — a player then sees a normal, seekable clip.
            '-ignore_editlist',
            '1',
            '-i',
            $source,
            '-c:v',
            'libvpx-vp9',
            '-b:v',
            '0',
            '-crf',
            (string) self::CRF,
            '-vf',
            sprintf('%s,setpts=N/(%d*TB)', self::VIDEO_FILTER, $rate),
            '-r',
            (string) $rate,
            '-fps_mode',
            'cfr',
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

    /**
     * Frame rate of the clip, from the frames it really carries.
     *
     * The container declares a duration of a few milliseconds for minutes of
     * video, so the only trustworthy pair is the frame count and the duration
     * the node reported in `X-Clip-Duration-Ms`.
     */
    private function frameRate(string $source, ?int $durationMillis): int
    {
        $probe = $this->probe($source);
        $seconds = $durationMillis !== null && $durationMillis > 0
            ? $durationMillis / 1000
            : $probe['duration'];

        if ($probe['frames'] < 1 || $seconds === null || $seconds <= 0) {
            return self::DEFAULT_FRAME_RATE;
        }

        $rate = (int) round($probe['frames'] / $seconds);

        return max(self::MIN_FRAME_RATE, min(self::MAX_FRAME_RATE, $rate));
    }

    /**
     * Frames and duration of [source], ignoring the edit list.
     *
     * @return array{frames: int, duration: float|null} frames 0 when the probe
     *                                                   cannot run
     */
    private function probe(string $source): array
    {
        $process = new Process([
            $this->cameraFfprobeBinary,
            '-v',
            'error',
            '-ignore_editlist',
            '1',
            '-select_streams',
            'v:0',
            '-count_packets',
            '-show_entries',
            'stream=nb_read_packets:format=duration',
            '-of',
            'default=noprint_wrappers=1',
            $source,
        ]);
        $process->setTimeout(self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (ProcessRuntimeException) {
            return ['frames' => 0, 'duration' => null];
        }

        if (!$process->isSuccessful()) {
            return ['frames' => 0, 'duration' => null];
        }

        $frames = 0;
        $duration = null;
        foreach (preg_split('/\R/', $process->getOutput()) ?: [] as $line) {
            if (str_starts_with($line, 'nb_read_packets=')) {
                $frames = (int) substr($line, \strlen('nb_read_packets='));
            } elseif (str_starts_with($line, 'duration=')) {
                $value = substr($line, \strlen('duration='));
                $duration = is_numeric($value) ? (float) $value : null;
            }
        }

        return ['frames' => $frames, 'duration' => $duration];
    }
}
