<?php

namespace App\Repository;

use App\Entity\ServerStat;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ServerStat>
 */
class ServerStatRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ServerStat::class);
    }

    /**
     * @return list<ServerStat>
     */
    public function findSince(\DateTimeImmutable $since): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.recordedAt >= :since')
            ->setParameter('since', $since)
            ->orderBy('s.recordedAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function pruneOlderThan(\DateTimeImmutable $cutoff): int
    {
        return (int) $this->createQueryBuilder('s')
            ->delete()
            ->where('s.recordedAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->execute();
    }
}
