<?php

namespace App\Repository;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ChatMessage> */
class ChatMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChatMessage::class);
    }

    /** @return ChatMessage[] Messages d'une conversation, du plus ancien au plus récent. */
    public function findByConversationOrdered(ChatConversation $conversation): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.conversation = :conversation')
            ->setParameter('conversation', $conversation)
            ->orderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** Dernier message d'une conversation (pour l'aperçu de liste). */
    public function findLastByConversation(ChatConversation $conversation): ?ChatMessage
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.conversation = :conversation')
            ->setParameter('conversation', $conversation)
            ->orderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Vrai si un message assistant est en attente ou en cours pour cet utilisateur (verrou 409) — waiting inclus : une requête en attente du modèle garde le verrou. */
    public function hasRunningAssistantMessage(DashboardUser $user): bool
    {
        $count = $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->join('m.conversation', 'c')
            ->andWhere('c.user = :user')
            ->andWhere('m.role = :role')
            ->andWhere('m.status IN (:statuses)')
            ->setParameter('user', $user)
            ->setParameter('role', ChatMessageRole::Assistant)
            ->setParameter('statuses', [ChatMessageStatus::Pending, ChatMessageStatus::Running, ChatMessageStatus::Waiting])
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /** Vrai si un message assistant est en attente ou en cours dans cette conversation. */
    public function hasPendingAssistantInConversation(ChatConversation $conversation): bool
    {
        $count = $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.role = :role')
            ->andWhere('m.status IN (:statuses)')
            ->setParameter('conversation', $conversation)
            ->setParameter('role', ChatMessageRole::Assistant)
            ->setParameter('statuses', [ChatMessageStatus::Pending, ChatMessageStatus::Running])
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Messages assistant qui gardent le verrou de génération (mêmes statuts
     * que hasRunningAssistantMessage) sans activité depuis plus de
     * $olderThanMinutes minutes : le worker a été interrompu (redémarrage,
     * kill) et plus rien ne clôturera le message. Sans ce filet, le verrou
     * bloque durablement l'utilisateur (nouveaux envois et suppression).
     *
     * `started_at` est réécrit à chaque tentative de génération, y compris lors
     * des relances « modèle indisponible » : une requête en attente légitime
     * reste donc récente.
     *
     * @return ChatMessage[]
     */
    public function findStaleInProgress(int $olderThanMinutes, int $limit = 20): array
    {
        $cutoff = new \DateTimeImmutable("-{$olderThanMinutes} minutes");

        return $this->createQueryBuilder('m')
            ->innerJoin('m.conversation', 'c')
            ->andWhere('m.role = :role')
            ->andWhere('m.status IN (:statuses)')
            ->andWhere('COALESCE(m.startedAt, m.createdAt) < :cutoff')
            ->setParameter('role', ChatMessageRole::Assistant)
            ->setParameter('statuses', [ChatMessageStatus::Pending, ChatMessageStatus::Running, ChatMessageStatus::Waiting])
            ->setParameter('cutoff', $cutoff)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Messages assistant terminés (done) sans résumé, terminés (réponse de
     * l'agent) depuis plus de $olderThanMinutes minutes — cibles du sweep de
     * mémoire (filet de sécurité). La jointure interne exclut les messages
     * orphelins (conversation supprimée entre-temps).
     *
     * @return ChatMessage[]
     */
    public function findUnsummarizedDone(int $olderThanMinutes = 1, int $limit = 20): array
    {
        $cutoff = new \DateTimeImmutable("-{$olderThanMinutes} minutes");

        return $this->createQueryBuilder('m')
            ->innerJoin('m.conversation', 'c')
            ->andWhere('m.role = :role')
            ->andWhere('m.status = :status')
            ->andWhere('m.summary IS NULL')
            ->andWhere('m.finishedAt IS NOT NULL')
            ->andWhere('m.finishedAt < :cutoff')
            ->setParameter('role', ChatMessageRole::Assistant)
            ->setParameter('status', ChatMessageStatus::Done)
            ->setParameter('cutoff', $cutoff)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** Dernier message user précédant un message assistant donné (question à l'origine de la réponse). */
    public function findLastUserMessageBefore(ChatMessage $assistantMessage): ?ChatMessage
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.role = :role')
            ->andWhere('m.id < :id')
            ->setParameter('conversation', $assistantMessage->getConversation())
            ->setParameter('role', ChatMessageRole::User)
            ->setParameter('id', $assistantMessage->getId())
            ->orderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Suppression en masse des messages d'une conversation (avant suppression de la conversation). */
    public function deleteAllForConversation(ChatConversation $conversation): void
    {
        $this->createQueryBuilder('m')
            ->delete()
            ->where('m.conversation = :conversation')
            ->setParameter('conversation', $conversation)
            ->getQuery()
            ->execute();
    }

    /**
     * Messages assistant done de l'utilisateur dont les mots-clés (colonne JSON)
     * contiennent au moins un des mots donnés (LIKE, scopé par user via la
     * jointure conversation — aucune fuite cross-user).
     *
     * @param array<int, string> $words
     * @return ChatMessage[]
     */
    public function searchKeywords(DashboardUser $user, array $words): array
    {
        if ($words === []) {
            return [];
        }
        $qb = $this->createQueryBuilder('m')
            ->join('m.conversation', 'c')
            ->andWhere('c.user = :user')
            ->andWhere('m.role = :role')
            ->andWhere('m.status = :status')
            ->andWhere('m.keywords IS NOT NULL')
            ->setParameter('user', $user)
            ->setParameter('role', ChatMessageRole::Assistant)
            ->setParameter('status', ChatMessageStatus::Done);

        $conditions = [];
        foreach (array_values($words) as $i => $word) {
            $conditions[] = "m.keywords LIKE :word{$i}";
            $qb->setParameter("word{$i}", '%'.$word.'%');
        }
        $qb->andWhere('('.implode(' OR ', $conditions).')');

        return $qb->getQuery()->getResult();
    }

    /**
     * Candidats de la recherche dans les conversations passées de l'utilisateur :
     * messages (user et assistant) dont le contenu, le résumé, les mots-clés ou
     * le titre de la conversation contiennent au moins un des mots donnés (LIKE,
     * scopé par user via la jointure conversation — aucune fuite cross-user).
     * Le départage (score, extraits, dédoublonnage par conversation) est fait
     * par ChatConversationSearchService.
     *
     * @param array<int, string> $words
     * @return ChatMessage[] du message le plus récent au plus ancien
     */
    public function searchUserHistory(DashboardUser $user, array $words, ?int $excludeConversationId, int $limit): array
    {
        if ($words === []) {
            return [];
        }
        $qb = $this->createQueryBuilder('m')
            ->join('m.conversation', 'c')
            ->andWhere('c.user = :user')
            ->andWhere('m.status = :status')
            ->setParameter('user', $user)
            ->setParameter('status', ChatMessageStatus::Done);

        if ($excludeConversationId !== null) {
            $qb->andWhere('c.id <> :exclude')->setParameter('exclude', $excludeConversationId);
        }

        $conditions = [];
        foreach (array_values($words) as $i => $word) {
            $conditions[] = "(m.content LIKE :word{$i} OR m.summary LIKE :word{$i} OR m.keywords LIKE :word{$i} OR c.title LIKE :word{$i})";
            $qb->setParameter("word{$i}", '%'.$word.'%');
        }

        return $qb->andWhere('('.implode(' OR ', $conditions).')')
            ->orderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
