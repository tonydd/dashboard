<?php

namespace App\Tests\Service;

use App\Entity\CameraEvent;
use App\Service\CameraClipTranscoder;
use App\Service\CameraMediaStorage;
use App\Service\ClipTranscodeException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CameraClipTranscoderTest extends KernelTestCase
{
    public function testConvertsTheClipAndDropsTheMp4(): void
    {
        $event = $this->createEvent(withMp4: true);

        try {
            $this->transcoder($this->stub('for arg in "$@"; do last="$arg"; done
printf webm-bytes > "$last"'))->transcode($event);

            $webm = $this->storage()->webmPath($event);
            self::assertSame($webm, $event->getWebmPath());
            self::assertSame(strlen('webm-bytes'), $event->getWebmBytes());
            self::assertNull($event->getClipPath(), 'Le MP4 d’origine part une fois le WebM écrit.');
            self::assertSame('webm-bytes', (string) file_get_contents($this->absolute($webm)));
            self::assertFileDoesNotExist($this->absolute($this->storage()->clipPath($event)));

            $row = $this->connection()->fetchAssociative(
                'SELECT clip_path, webm_path, webm_bytes FROM camera_event WHERE id = ?',
                [$event->getId()],
            );
            self::assertSame($webm, $row['webm_path']);
            self::assertSame(strlen('webm-bytes'), (int) $row['webm_bytes']);
            self::assertNull($row['clip_path']);
        } finally {
            $this->removeEvent($event);
        }
    }

    public function testFailedConversionKeepsTheMp4(): void
    {
        $event = $this->createEvent(withMp4: true);
        $clip = $this->storage()->clipPath($event);

        try {
            try {
                $this->transcoder($this->stub('echo "libvpx missing" >&2; exit 1'))->transcode($event);
                self::fail('Un ffmpeg en échec doit lever ClipTranscodeException.');
            } catch (ClipTranscodeException) {
                // Attendu : Messenger réessaiera le message.
            }

            self::assertNull($event->getWebmPath(), 'Aucun WebM n’est référencé quand ffmpeg échoue.');
            self::assertSame($clip, $event->getClipPath(), 'Le clip source reste pour la tentative suivante.');
            self::assertFileExists($this->absolute($clip));
            self::assertFileDoesNotExist($this->absolute($this->storage()->webmPath($event)));
        } finally {
            $this->removeEvent($event);
        }
    }

    public function testEventWithoutClipIsLeftUntouched(): void
    {
        $event = $this->createEvent(withMp4: false);

        try {
            $this->transcoder('/bin/false')->transcode($event);

            self::assertNull($event->getWebmPath());
            self::assertNull($event->getClipPath());
        } finally {
            $this->removeEvent($event);
        }
    }

    /**
     * Node clips announce a few milliseconds of video for minutes of frames:
     * the timeline has to be rebuilt from the frame count, not from the file.
     */
    public function testRebuildsTheTimelineFromTheFrameCount(): void
    {
        $event = $this->createEvent(withMp4: true);
        $event->setClipDurationMs(18_600);
        $this->entityManager()->flush();
        $arguments = sys_get_temp_dir().'/watchdog-ffmpeg-args-'.bin2hex(random_bytes(6));

        try {
            $this->transcoder(
                $this->stub(str_replace(
                    'ARGS_FILE',
                    escapeshellarg($arguments),
                    <<<'SH'
printf '%s\n' "$@" > ARGS_FILE
for arg in "$@"; do last="$arg"; done
printf webm-bytes > "$last"
SH,
                )),
                $this->stub("printf 'nb_read_packets=275\nduration=0.028000\n'"),
            )->transcode($event);

            $argv = explode("\n", trim((string) file_get_contents($arguments)));
            self::assertContains('-ignore_editlist', $argv, 'L’edit list du clip est ignorée.');
            self::assertContains(
                'scale=-2:360,setpts=N/(15*TB)',
                $argv,
                '275 images pour 18,6 s : la timeline est reconstruite à 15 i/s.',
            );
            $rateAt = array_search('-r', $argv, true);
            self::assertIsInt($rateAt);
            self::assertSame('15', $argv[$rateAt + 1]);
        } finally {
            @unlink($arguments);
            $this->removeEvent($event);
        }
    }

    private function transcoder(string $binary, ?string $probe = null): CameraClipTranscoder
    {
        return new CameraClipTranscoder(
            $this->entityManager(),
            $this->storage(),
            $binary,
            $probe ?? $this->stub('echo nb_read_packets=0'),
        );
    }

    /** Writes an executable stub that stands in for ffmpeg. */
    private function stub(string $body): string
    {
        $path = sys_get_temp_dir().'/watchdog-ffmpeg-'.bin2hex(random_bytes(6));
        file_put_contents($path, "#!/bin/sh\n".$body."\n");
        chmod($path, 0o755);

        return $path;
    }

    private function createEvent(bool $withMp4): CameraEvent
    {
        $event = new CameraEvent('transcode-test-'.bin2hex(random_bytes(4)), new \DateTimeImmutable(), 0.5);
        $this->entityManager()->persist($event);
        $this->entityManager()->flush();

        if ($withMp4) {
            $relative = $this->storage()->clipPath($event);
            file_put_contents($this->absolute($relative), "\x00\x00\x00\x18ftypmp42");
            $event->setClipPath($relative)->setClipBytes(12);
            $this->entityManager()->flush();
        }

        return $event;
    }

    private function absolute(string $relative): string
    {
        $absolute = $this->storage()->absolutePath($relative);
        self::assertNotNull($absolute);

        return $absolute;
    }

    private function removeEvent(CameraEvent $event): void
    {
        $entityManager = $this->entityManager();
        $this->storage()->delete($event->getSnapshotPath());
        $this->storage()->delete($event->getClipPath());
        $this->storage()->delete($event->getWebmPath());
        $managed = $entityManager->find(CameraEvent::class, $event->getId());
        if ($managed !== null) {
            $entityManager->remove($managed);
            $entityManager->flush();
        }
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function storage(): CameraMediaStorage
    {
        return static::getContainer()->get(CameraMediaStorage::class);
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->entityManager()->getConnection();
    }
}
