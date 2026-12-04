<?php

namespace App\MessageHandler;

use App\Entity\ChatMessage;
use App\Enum\ChatMessageStatus;
use App\Message\GenerateChatReply;
use App\Service\Chat\ChatAgentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Consomme GenerateChatReply (transport async) : fait passer le message
 * assistant de pending à running puis délègue la génération. Ne garde aucun
 * état en mémoire ; un message déjà traité (ex. redémarrage du worker) est
 * ignoré.
 */
#[AsMessageHandler]
final readonly class GenerateChatReplyHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private ChatAgentService $agentService,
    ) {
    }

    public function __invoke(GenerateChatReply $message): void
    {
        $chatMessage = $this->em->find(ChatMessage::class, $message->chatMessageId);
        if (!$chatMessage instanceof ChatMessage || $chatMessage->getStatus() !== ChatMessageStatus::Pending) {
            return;
        }
        $chatMessage->setStatus(ChatMessageStatus::Running);
        $chatMessage->setStartedAt(new \DateTimeImmutable());
        $this->em->flush();

        // Pas de résumé ici : il est généré par le sweep de mémoire, 1h après
        // le dernier échange (voir ChatMemorySweepHandler), pour laisser le
        // temps à la conversation d'évoluer. La commande app:chat:summarize
        // permet de forcer la génération immédiate (tests).
        try {
            $this->agentService->generate($chatMessage);
        } catch (\Throwable $e) {
            $chatMessage->setStatus(ChatMessageStatus::Error);
            $chatMessage->setError('Erreur interne lors de la génération.');
            $chatMessage->setFinishedAt(new \DateTimeImmutable());
            $this->em->flush();
        }
    }
}
