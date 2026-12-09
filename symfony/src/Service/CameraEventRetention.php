<?php

namespace App\Service;

use App\Entity\CameraEvent;
use App\Enum\KeyValueKey;
use App\Repository\CameraEventRepository;
use App\Repository\KeyValueRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps the `camera_event` table and the media volume bounded.
 *
 * Two rules: nothing older than the retention window, and at most
 * `maxPerCamera` events per camera (a busy camera at the 10 events/minute rate
 * limit would otherwise fill the disk). The age pass runs at most once per hour,
 * guarded by a key-value timestamp so it never blocks a request for long.
 */
class CameraEventRetention
{
    private const INTERVAL_SECONDS = 3600;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CameraEventRepository $events,
        private readonly CameraMediaStorage $storage,
        private readonly KeyValueRepository $keyValues,
        private readonly int $cameraEventRetentionDays,
        private readonly int $cameraEventMaxPerCamera,
    ) {
    }

    public function pruneIfDue(): void
    {
        $updatedAt = $this->keyValues->getUpdatedAt(KeyValueKey::CameraEventPrune);
        if ($updatedAt !== null && (int) $updatedAt->format('U') > time() - self::INTERVAL_SECONDS) {
            return;
        }
        $this->keyValues->setValue(
            KeyValueKey::CameraEventPrune,
            (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        );

        $cutoff = new \DateTimeImmutable(sprintf('-%d days', max(1, $this->cameraEventRetentionDays)));
        do {
            $batch = $this->events->findOlderThan($cutoff, 200);
            foreach ($batch as $event) {
                $this->delete($event);
            }
            $this->entityManager->flush();
        } while ($batch !== []);
    }

    /** Drops the oldest events of [camera] beyond the cap. */
    public function pruneCamera(string $camera): void
    {
        $overflow = $this->events->findOverflow($camera, max(1, $this->cameraEventMaxPerCamera));
        if ($overflow === []) {
            return;
        }
        foreach ($overflow as $event) {
            $this->delete($event);
        }
        $this->entityManager->flush();
    }

    private function delete(CameraEvent $event): void
    {
        $this->storage->delete($event->getSnapshotPath());
        $this->storage->delete($event->getClipPath());
        $this->storage->delete($event->getWebmPath());
        $this->entityManager->remove($event);
    }
}
