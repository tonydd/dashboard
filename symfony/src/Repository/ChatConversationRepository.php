<?php

namespace App\Repository;

use App\Entity\ChatConversation;
use App\Entity\DashboardUser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ChatConversation> */
class ChatConversationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChatConversation::class);
    }

    /** @return ChatConversation[] Conversations non archivées, plus récentes d'abord. */
    public function findActiveByUser(DashboardUser $user, int $limit = 20): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.archived = false')
            ->setParameter('user', $user)
            ->orderBy('c.updatedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return ChatConversation[] Conversations archivées, plus récentes d'abord. */
    public function findArchivedByUser(DashboardUser $user, int $limit = 20): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.archived = true')
            ->setParameter('user', $user)
            ->orderBy('c.updatedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** Nombre de conversations actives (non archivées) de l'utilisateur. */
    public function countActiveByUser(DashboardUser $user): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.user = :user')
            ->andWhere('c.archived = false')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Conversation active la plus ancienne de l'utilisateur (candidate à l'archivage auto). */
    public function findOldestActiveByUser(DashboardUser $user): ?ChatConversation
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.archived = false')
            ->setParameter('user', $user)
            ->orderBy('c.updatedAt', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Conversation appartenant à l'utilisateur, sinon null (404, pas de fuite cross-user). */
    public function findOneByUser(int $id, DashboardUser $user): ?ChatConversation
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.id = :id')
            ->andWhere('c.user = :user')
            ->setParameter('id', $id)
            ->setParameter('user', $user)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
