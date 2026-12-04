<?php

namespace App\Scheduler\Handler;

use App\Message\SummarizeChatMessage;
use App\Repository\ChatMessageRepository;
use App\Scheduler\Message\ChatMemorySweepMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Filet de sécurité de la mémoire chat : dispatche SummarizeChatMessage
 * (transport async, jamais d'appel LLM bloquant ici) pour les messages
 * assistant done sans résumé terminés depuis plus d'1 minute (1 min après la
 * réponse de l'agent — avant, il n'y a rien à résumer). Max 20 par sweep.
 */
#[AsMessageHandler]
final readonly class ChatMemorySweepHandler
{
    private const SWEEP_DELAY_MINUTES = 1;

    public function __construct(
        private ChatMessageRepository $messages,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(ChatMemorySweepMessage $message): void
    {
        foreach ($this->messages->findUnsummarizedDone(self::SWEEP_DELAY_MINUTES, 20) as $chatMessage) {
            $this->bus->dispatch(new SummarizeChatMessage((int) $chatMessage->getId()));
        }
    }
}
