<?php

namespace App\Service;

use App\Entity\CameraEvent;
use App\Repository\CameraEventRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps the `camera_event` table and the media volume bounded.
 *
 * Two rules replace the former age-based purge. First, a global space budget:
 * once snapshots and WebM renditions together exceed the budget, the oldest
 * videos are released (the event row and its snapshot survive), then whole
 * events are deleted oldest first, down to 95 % of the budget. Second, a
 * per-camera video quota on a rolling 24 h window: beyond it, the oldest video
 * of the same camera is released instead of the new one. Releasing a video only
 * drops the file and nulls its path and size — the row and the snapshot stay.
 */
class CameraEventRetention
{
    private const BATCH_SIZE = 200;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CameraEventRepository $events,
        private readonly CameraMediaStorage $storage,
        private readonly int $cameraMediaMaxBytes,
        private readonly int $cameraVideosPerCameraPerDay,
    ) {
    }

    /**
     * Rolling 24 h video quota for the camera of [event].
     *
     * Runs right after a video is stored: once the camera is over the quota,
     * its oldest video inside the window is released, never the event that just
     * arrived. A MP4 waiting for conversion is never evicted here by design.
     */
    public function enforceDailyVideoQuota(CameraEvent $event): void
    {
        $since = $event->getDetectedAt()->modify('-24 hours');

        while ($this->events->countVideosSince($event->getCamera(), $since) > max(1, $this->cameraVideosPerCameraPerDay)) {
            $oldest = $this->events->findOldestVideoSince(
                $event->getCamera(),
                $since,
                excludeId: (int) $event->getId(),
                limit: 1,
            );
            if ($oldest === []) {
                return;
            }
            $this->releaseVideo($oldest[0]);
            $this->entityManager->flush();
        }
    }

    /** Global space budget over snapshots and WebM renditions. */
    public function enforceMediaBudget(): void
    {
        $usage = $this->events->sumDurableBytes();
        if ($usage <= $this->cameraMediaMaxBytes) {
            return;
        }
        $target = (int) floor($this->cameraMediaMaxBytes * 0.95);

        // Videos first: releasing a WebM drops one file without losing the
        // event nor its snapshot. The budget is decremented as events go, so
        // the pass stops on the target instead of overshooting by a whole
        // batch; each batch then resynchronises against the database.
        while ($usage > $target) {
            $batch = $this->events->findOldestWithWebm(self::BATCH_SIZE);
            if ($batch === []) {
                break;
            }
            foreach ($batch as $event) {
                $usage -= (int) $event->getWebmBytes() + (int) $event->getClipBytes();
                $this->releaseVideo($event);
                if ($usage <= $target) {
                    break;
                }
            }
            $this->entityManager->flush();
            $usage = $this->events->sumDurableBytes();
        }

        // Every video is gone but the budget is still exceeded: the events
        // themselves go, oldest first.
        while ($usage > $target) {
            $batch = $this->events->findOldest(self::BATCH_SIZE);
            if ($batch === []) {
                return;
            }
            foreach ($batch as $event) {
                $usage -= (int) $event->getSnapshotBytes()
                    + (int) $event->getWebmBytes()
                    + (int) $event->getClipBytes();
                $this->delete($event);
                if ($usage <= $target) {
                    break;
                }
            }
            $this->entityManager->flush();
            $usage = $this->events->sumDurableBytes();
        }
    }

    /**
     * @return array{usedBytes: int, budgetBytes: int, usedPercent: int, events: int, oldestDetectedAt: ?\DateTimeImmutable}
     */
    public function mediaUsage(): array
    {
        $usedBytes = $this->events->sumDurableBytes();

        return [
            'usedBytes' => $usedBytes,
            'budgetBytes' => $this->cameraMediaMaxBytes,
            'usedPercent' => $this->cameraMediaMaxBytes > 0
                ? (int) round(100 * $usedBytes / $this->cameraMediaMaxBytes)
                : 0,
            'events' => $this->events->countEvents(null),
            'oldestDetectedAt' => $this->events->findOldestDetectedAt(),
        ];
    }

    private function releaseVideo(CameraEvent $event): void
    {
        $this->storage->delete($event->getWebmPath());
        $this->storage->delete($event->getClipPath());
        $event->setWebmPath(null)->setWebmBytes(null)->setClipPath(null)->setClipBytes(null);
    }

    private function delete(CameraEvent $event): void
    {
        $this->storage->delete($event->getSnapshotPath());
        $this->storage->delete($event->getClipPath());
        $this->storage->delete($event->getWebmPath());
        $this->entityManager->remove($event);
    }
}
