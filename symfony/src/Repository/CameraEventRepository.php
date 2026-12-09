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

    /**
     * Events beyond the per-camera cap, oldest first.
     *
     * @return list<CameraEvent>
     */
    public function findOverflow(string $camera, int $keep): array
    {
        $ids = $this->createQueryBuilder('event')
            ->select('event.id')
            ->andWhere('event.camera = :camera')
            ->setParameter('camera', $camera)
            ->orderBy('event.detectedAt', 'DESC')
            ->addOrderBy('event.id', 'DESC')
            ->setMaxResults(10000)
            ->getQuery()
            ->getSingleColumnResult();

        $stale = array_slice($ids, $keep);
        if ($stale === []) {
            return [];
        }

        return $this->findBy(['id' => $stale]);
    }

    /** @return list<CameraEvent> */
    public function findOlderThan(\DateTimeImmutable $cutoff, int $limit = 500): array
    {
        return $this->createQueryBuilder('event')
            ->andWhere('event.createdAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->orderBy('event.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
