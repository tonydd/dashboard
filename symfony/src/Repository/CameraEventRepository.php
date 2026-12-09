<?php

namespace App\Repository;

use App\Entity\CameraEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CameraEvent>
 */
class CameraEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CameraEvent::class);
    }

    /** @return list<CameraEvent> */
    public function findRecent(?string $camera, int $limit, int $offset = 0): array
    {
        $builder = $this->createQueryBuilder('event')
            ->orderBy('event.detectedAt', 'DESC')
            ->addOrderBy('event.id', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset);

        if ($camera !== null) {
            $builder->andWhere('event.camera = :camera')->setParameter('camera', $camera);
        }

        return $builder->getQuery()->getResult();
    }

    /** Total number of events, optionally for a single camera. */
    public function countEvents(?string $camera): int
    {
        $builder = $this->createQueryBuilder('event')->select('COUNT(event.id)');

        if ($camera !== null) {
            $builder->andWhere('event.camera = :camera')->setParameter('camera', $camera);
        }

        return (int) $builder->getQuery()->getSingleScalarResult();
    }

    /** Total bytes of the durable media (snapshots and WebM renditions). */
    public function sumDurableBytes(): int
    {
        $value = $this->createQueryBuilder('event')
            ->select('SUM(COALESCE(event.snapshotBytes, 0) + COALESCE(event.webmBytes, 0))')
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $value;
    }

    /** Videos (MP4 or WebM still on disk) of [camera] since [since]. */
    public function countVideosSince(string $camera, \DateTimeImmutable $since): int
    {
        return (int) $this->videosSinceBuilder($camera, $since)
            ->select('COUNT(event.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Oldest videos of [camera] since [since], skipping [excludeId].
     *
     * @return list<CameraEvent>
     */
    public function findOldestVideoSince(string $camera, \DateTimeImmutable $since, int $excludeId, int $limit = 200): array
    {
        return $this->videosSinceBuilder($camera, $since)
            ->andWhere('event.id != :exclude')
            ->setParameter('exclude', $excludeId)
            ->orderBy('event.detectedAt', 'ASC')
            ->addOrderBy('event.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return list<CameraEvent> */
    public function findOldestWithWebm(int $limit): array
    {
        return $this->createQueryBuilder('event')
            ->andWhere('event.webmPath IS NOT NULL')
            ->orderBy('event.detectedAt', 'ASC')
            ->addOrderBy('event.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return list<CameraEvent> */
    public function findOldest(int $limit): array
    {
        return $this->createQueryBuilder('event')
            ->orderBy('event.detectedAt', 'ASC')
            ->addOrderBy('event.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** Oldest detection still stored, null when the table is empty. */
    public function findOldestDetectedAt(): ?\DateTimeImmutable
    {
        $value = $this->createQueryBuilder('event')
            ->select('MIN(event.detectedAt)')
            ->getQuery()
            ->getSingleScalarResult();

        return $value !== null ? new \DateTimeImmutable($value) : null;
    }

    private function videosSinceBuilder(string $camera, \DateTimeImmutable $since): \Doctrine\ORM\QueryBuilder
    {
        return $this->createQueryBuilder('event')
            ->andWhere('event.camera = :camera')
            ->setParameter('camera', $camera)
            ->andWhere('event.detectedAt >= :since')
            ->setParameter('since', $since)
            ->andWhere('event.webmPath IS NOT NULL OR event.clipPath IS NOT NULL');
    }
}
