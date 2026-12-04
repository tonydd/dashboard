<?php

namespace App\MessageHandler;

use App\Entity\ChatMessage;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Message\SummarizeChatMessage;
use App\Service\Chat\ChatMemoryService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Consomme SummarizeChatMessage (transport async) : ne traite que les
 * messages assistant terminés (done) sans résumé. Ne plante JAMAIS :
 * message ou conversation supprimé entre-temps, LLM indisponible, etc.
 * Toute erreur est avalée (le sweep ne retient de toute façon que les
 * messages dont la conversation existe encore).
 */
#[AsMessageHandler]
final readonly class SummarizeChatMessageHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private ChatMemoryService $memoryService,
    ) {
    }

    public function __invoke(SummarizeChatMessage $message): void
    {
        try {
            $chatMessage = $this->em->find(ChatMessage::class, $message->chatMessageId);
            if (!$chatMessage instanceof ChatMessage
                || $chatMessage->getRole() !== ChatMessageRole::Assistant
                || $chatMessage->getStatus() !== ChatMessageStatus::Done
                || $chatMessage->getSummary() !== null
                || $chatMessage->getFinishedAt() === null) {
                return;
            }

            $this->memoryService->summarize($chatMessage);
        } catch (\Throwable) {
            // Conversation supprimée entre-temps ou erreur LLM : on avale tout.
        }
    }
}
