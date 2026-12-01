<?php

namespace App\Repository;

use App\Entity\HeatingStat;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HeatingStat>
 */
class HeatingStatRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HeatingStat::class);
    }

    /**
     * Latest recorded row per climate entity; used to detect whether the
     * pushed state changed since the last sample.
     *
     * @return array<string, HeatingStat> keyed by entity_id
     */
    public function findLatestPerEntity(): array
    {
        $rows = $this->createQueryBuilder('h')
            ->where('h.ts >= :since')
            ->setParameter('since', new \DateTimeImmutable('-2 days'))
            ->orderBy('h.ts', 'ASC')
            ->getQuery()
            ->getResult();

        $latest = [];
        foreach ($rows as $row) {
            $latest[$row->getEntityId()] = $row;
        }

        return $latest;
    }

    /**
     * @return list<HeatingStat>
     */
    public function findSince(\DateTimeImmutable $since): array
    {
        return $this->createQueryBuilder('h')
            ->andWhere('h.ts >= :since')
            ->setParameter('since', $since)
            ->orderBy('h.ts', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function pruneOlderThan(\DateTimeImmutable $cutoff): int
    {
        return (int) $this->createQueryBuilder('h')
            ->delete()
            ->where('h.ts < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->execute();
    }
}
