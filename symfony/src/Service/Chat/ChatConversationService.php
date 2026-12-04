<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\DashboardUser;
use App\Repository\ChatConversationRepository;
use App\Repository\ChatMessageRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Création, archivage et suppression des conversations d'un utilisateur.
 * Règle métier : au-delà de MAX_ACTIVE_CONVERSATIONS actives, la plus ancienne
 * conversation active est archivée automatiquement à la création d'une
 * nouvelle (jamais supprimée automatiquement, flag `archived` uniquement ;
 * la suppression définitive est explicite, via delete()).
 */
final readonly class ChatConversationService
{
    public const MAX_ACTIVE_CONVERSATIONS = 10;

    public function __construct(
        private EntityManagerInterface $em,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
    ) {
    }

    /** Crée une conversation pour l'utilisateur, en appliquant l'archivage auto si besoin. */
    public function createFor(DashboardUser $user, ?string $title): ChatConversation
    {
        $conversation = (new ChatConversation())->setUser($user);
        if ($title !== null && trim($title) !== '') {
            $conversation->setTitle(mb_substr(trim($title), 0, 200));
        }
        $this->em->persist($conversation);
        $this->em->flush();

        $this->archiveOldestActiveIfOverLimit($user);

        return $conversation;
    }

    /** Archive ou désarchive une conversation (le scoping user est fait par l'appelant). */
    public function setArchived(ChatConversation $conversation, bool $archived): void
    {
        $conversation->setArchived($archived);
        $this->em->flush();
    }

    /**
     * Supprime définitivement une conversation et tous ses messages.
     * Le scoping user et l'absence de génération en cours sont vérifiés par l'appelant.
     */
    public function delete(ChatConversation $conversation): void
    {
        $this->messages->deleteAllForConversation($conversation);
        $this->em->remove($conversation);
        $this->em->flush();
    }

    /**
     * Si l'utilisateur dépasse la limite d'actives (la nouvelle comprise),
     * archive la plus ancienne — sauf si une génération y est en cours.
     */
    private function archiveOldestActiveIfOverLimit(DashboardUser $user): void
    {
        if ($this->conversations->countActiveByUser($user) <= self::MAX_ACTIVE_CONVERSATIONS) {
            return;
        }
        $oldest = $this->conversations->findOldestActiveByUser($user);
        if ($oldest === null || $this->messages->hasPendingAssistantInConversation($oldest)) {
            // Ne jamais archiver une conversation dont une génération est en cours.
            return;
        }
        $oldest->setArchived(true);
        $this->em->flush();
    }
}
