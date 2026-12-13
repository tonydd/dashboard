<?php

namespace App\Scheduler\Handler;

use App\Message\ConsolidateDailyProfilesMessage;
use App\Scheduler\Message\ChatDailyProfileMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Reçoit le déclencheur de 04:30 et dispatche le travail sur le transport
 * async : la consolidation appelle le LLM local une à deux fois par
 * utilisateur (plusieurs minutes possibles), ce qui retarderait les crons de
 * la minute (notifications) si elle tournait dans le worker du scheduler.
 */
#[AsMessageHandler]
final readonly class ChatDailyProfileHandler
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function __invoke(ChatDailyProfileMessage $message): void
    {
        $this->bus->dispatch(new ConsolidateDailyProfilesMessage());
    }
}
