<?php

namespace App\Service;

use App\Repository\CameraEventRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Balayage du volume média, en rattrapage de la course rétention/worker.
 *
 * La conversion ffmpeg peut durer jusqu'à 300 s : entre l'écriture du fichier
 * et le flush de la ligne correspondante, un fichier peut sembler orphelin.
 * Chaque fichier plus récent que la période de grâce est donc ignoré. Le
 * balayage supprime aussi les fichiers réellement orphelins (événement
 * supprimé entre-temps, écriture interrompue) et renseigne les tailles NULL
 * des événements antérieurs à la colonne snapshot_bytes.
 */
class CameraMediaMaintenance
{
    private const NAME_PATTERN = '/^(\d+)-(snapshot\.jpg|clip\.mp4|clip\.webm)$/';
    private const BATCH_SIZE = 200;

    public function __construct(
        private readonly CameraMediaStorage $storage,
        private readonly CameraEventRepository $events,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly int $cameraMediaSweepGraceHours,
    ) {
    }

    /**
     * @return array{orphans: list<string>, backfilled: int, usedBytes: int}
     */
    public function sweep(bool $dryRun = false, ?int $graceHours = null): array
    {
        $grace = $graceHours ?? $this->cameraMediaSweepGraceHours;
        $cutoff = (new \DateTimeImmutable())->modify(sprintf('-%d hours', max(0, $grace)))->getTimestamp();

        $orphans = [];
        $backfilled = 0;
        $pendingIds = [];
        $pathsById = [];

        foreach ($this->storage->scanFiles() as $relative => $size) {
            $name = basename($relative);
            if (!preg_match(self::NAME_PATTERN, $name, $matches)) {
                continue;
            }
            $absolute = $this->storage->absolutePath($relative);
            if ($absolute === null || @filemtime($absolute) === false || (int) @filemtime($absolute) >= $cutoff) {
                continue;
            }

            $id = (int) $matches[1];
            $pendingIds[$id] = true;
            $pathsById[$id][] = ['relative' => $relative, 'column' => $matches[2], 'size' => $size];

            if (\count($pendingIds) >= self::BATCH_SIZE) {
                [$pendingIds, $orphans, $backfilled] = $this->processBatch(
                    array_keys($pendingIds),
                    $pathsById,
                    $orphans,
                    $backfilled,
                    $dryRun,
                );
                $pendingIds = [];
                $pathsById = [];
            }
        }

        if ($pendingIds !== []) {
            [$pendingIds, $orphans, $backfilled] = $this->processBatch(
                array_keys($pendingIds),
                $pathsById,
                $orphans,
                $backfilled,
                $dryRun,
            );
        }

        return ['orphans' => $orphans, 'backfilled' => $backfilled, 'usedBytes' => $this->storage->usedBytes()];
    }

    /**
     * @param list<int> $ids
     * @param array<int, list<array{relative: string, column: string, size: int}>> $pathsById
     * @param list<string> $orphans
     *
     * @return array{0: list<int>, 1: list<string>, 2: int}
     */
    private function processBatch(array $ids, array $pathsById, array $orphans, int $backfilled, bool $dryRun): array
    {
        $loaded = [];
        foreach ($this->events->findBy(['id' => $ids]) as $event) {
            $loaded[(int) $event->getId()] = $event;
        }

        foreach ($pathsById as $id => $files) {
            $event = $loaded[$id] ?? null;
            foreach ($files as $file) {
                $path = match ($file['column']) {
                    'snapshot.jpg' => $event?->getSnapshotPath(),
                    'clip.mp4' => $event?->getClipPath(),
                    'clip.webm' => $event?->getWebmPath(),
                    default => null,
                };
                if ($event === null || $path !== $file['relative']) {
                    // Orphelin : la ligne n'existe plus ou ne référence pas ce
                    // fichier — le média peut partir sans risque.
                    if (!$dryRun) {
                        $this->storage->delete($file['relative']);
                        $this->logger->warning('Fichier média orphelin supprimé', ['path' => $file['relative']]);
                    }
                    $orphans[] = $file['relative'];

                    continue;
                }
                $bytes = match ($file['column']) {
                    'snapshot.jpg' => $event->getSnapshotBytes(),
                    'clip.mp4' => $event->getClipBytes(),
                    'clip.webm' => $event->getWebmBytes(),
                    default => null,
                };
                if ($bytes === null && !$dryRun) {
                    $size = $file['size'];
                    match ($file['column']) {
                        'snapshot.jpg' => $event->setSnapshotBytes($size),
                        'clip.mp4' => $event->setClipBytes($size),
                        'clip.webm' => $event->setWebmBytes($size),
                        default => null,
                    };
                    $backfilled++;
                }
            }
        }

        if (!$dryRun) {
            $this->entityManager->flush();
        }

        return [[], $orphans, $backfilled];
    }
}
