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
    /**
     * Nombre maximal de tentatives de résumé par message : au-delà, le sweep ne
     * le reprend plus (le résumé restera absent). Le plafond existe parce que
     * l'échec est silencieux côté Messenger (le handler avale l'exception) :
     * sans lui, un backend LLM durablement incapable de résumer rejouait les
     * mêmes messages à chaque minute, indéfiniment. Réarmement volontaire :
     * `app:chat:summarize --message-id=N` ou `--reset-attempts`.
     */
    public const MAX_SUMMARY_ATTEMPTS = 5;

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
     * orphelins (conversation supprimée entre-temps). Les messages qui ont
     * déjà atteint MAX_SUMMARY_ATTEMPTS échecs sont écartés : ils ne seront
     * repris que par un réarmement explicite.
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
            ->andWhere('m.summaryAttempts < :maxAttempts')
            ->andWhere('m.finishedAt IS NOT NULL')
            ->andWhere('m.finishedAt < :cutoff')
            ->setParameter('role', ChatMessageRole::Assistant)
            ->setParameter('status', ChatMessageStatus::Done)
            ->setParameter('maxAttempts', self::MAX_SUMMARY_ATTEMPTS)
            ->setParameter('cutoff', $cutoff)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Réarme les messages abandonnés par le sweep (compteur au plafond, résumé
     * toujours absent) après correction de la cause — geste d'opérateur, via
     * `app:chat:summarize --reset-attempts`. Retourne le nombre de messages
     * réarmés.
     */
    public function resetExhaustedSummaryAttempts(): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->update(ChatMessage::class, 'm')
            ->set('m.summaryAttempts', '0')
            ->where('m.role = :role')
            ->andWhere('m.status = :status')
            ->andWhere('m.summary IS NULL')
            ->andWhere('m.summaryAttempts >= :maxAttempts')
            ->setParameter('role', ChatMessageRole::Assistant->value)
            ->setParameter('status', ChatMessageStatus::Done->value)
            ->setParameter('maxAttempts', self::MAX_SUMMARY_ATTEMPTS)
            ->getQuery()
            ->execute();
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
     * Messages assistant terminés dont la réponse est tombée dans la fenêtre,
     * du plus ancien au plus récent — matière de la consolidation nocturne du
     * profil. En cas de dépassement de $limit, les réponses les plus récentes
     * sont conservées. La jointure interne exclut les messages orphelins.
     *
     * @return ChatMessage[] ordre chronologique
     */
    public function findAssistantDoneBetween(\DateTimeImmutable $from, \DateTimeImmutable $to, int $limit = 400): array
    {
        $messages = $this->createQueryBuilder('m')
            ->innerJoin('m.conversation', 'c')
            ->addSelect('c')
            ->andWhere('m.role = :role')
            ->andWhere('m.status = :status')
            ->andWhere('m.finishedAt >= :from')
            ->andWhere('m.finishedAt < :to')
            ->setParameter('role', ChatMessageRole::Assistant)
            ->setParameter('status', ChatMessageStatus::Done)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_reverse($messages);
    }

    /**
     * Messages d'un utilisateur dans les conversations demandées, écrits dans
     * la fenêtre — lecture à la demande de la consolidation nocturne. Le filtre
     * `c.user` est la garde contre un identifiant halluciné ou emprunté à un
     * autre compte : il ne renvoie alors aucun message.
     *
     * @param array<int, int> $conversationIds
     * @return ChatMessage[] ordre chronologique
     */
    public function findBetweenForUserConversations(DashboardUser $user, array $conversationIds, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit = 200): array
    {
        if ($conversationIds === []) {
            return [];
        }

        return $this->createQueryBuilder('m')
            ->innerJoin('m.conversation', 'c')
            ->andWhere('c.user = :user')
            ->andWhere('c.id IN (:ids)')
            ->andWhere('m.createdAt >= :from')
            ->andWhere('m.createdAt < :to')
            ->setParameter('user', $user)
            ->setParameter('ids', array_values($conversationIds))
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
