<?php

namespace App\Repository;

use App\Entity\SolarStat;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SolarStat>
 */
class SolarStatRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SolarStat::class);
    }

    public function findLast(): ?SolarStat
    {
        return $this->createQueryBuilder('s')
            ->orderBy('s.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    /**
     * Production maximale (W) jamais enregistrée : sert à estimer la
     * puissance crête (kWp) de l'installation pour la prévision forecast.solar.
     */
    public function findMaxProduction(): float
    {
        $value = $this->createQueryBuilder('s')
            ->select('MAX(s.production)')
            ->getQuery()
            ->getSingleScalarResult();

        return is_numeric($value) ? (float) $value : 0.0;
    }

    public function deleteByIds(array $ids): mixed
    {
        return $this->createQueryBuilder('s')
            ->delete()
            ->andWhere('s.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }
}
