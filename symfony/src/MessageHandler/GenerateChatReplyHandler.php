<?php

namespace App\MessageHandler;

use App\Entity\ChatMessage;
use App\Enum\ChatMessageStatus;
use App\Message\GenerateChatReply;
use App\Service\Chat\ChatStreamService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Consomme GenerateChatReply (transport async) : fait passer le message
 * assistant de pending à running puis délègue la génération. Ne garde aucun
 * état en mémoire ; un message déjà traité (ex. redémarrage du worker) est
 * ignoré.
 *
 * La génération passe par ChatStreamService (même pipeline que le flux SSE
 * du ChatController) avec un émetteur no-op : une seule implémentation de la
 * génération pour les deux transports.
 */
#[AsMessageHandler]
final readonly class GenerateChatReplyHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private ChatStreamService $streamService,
    ) {
    }

    public function __invoke(GenerateChatReply $message): void
    {
        $chatMessage = $this->em->find(ChatMessage::class, $message->chatMessageId);
        if (!$chatMessage instanceof ChatMessage || $chatMessage->getStatus() !== ChatMessageStatus::Pending) {
            return;
        }

        // Pas de résumé ici : il est généré par le sweep de mémoire, 1 min après
        // la réponse de l'agent (voir ChatMemorySweepHandler). La commande
        // app:chat:summarize permet de forcer la génération immédiate.
        try {
            $this->streamService->generate($chatMessage, static fn (string $event, array $payload): null => null);
        } catch (\Throwable) {
            if ($chatMessage->getStatus() !== ChatMessageStatus::Done) {
                $chatMessage->setStatus(ChatMessageStatus::Error);
                $chatMessage->setError('Erreur interne lors de la génération.');
                $chatMessage->setFinishedAt(new \DateTimeImmutable());
                $this->em->flush();
            }
        }
    }
}
