<?php

namespace App\Scheduler\Handler;

use App\Scheduler\Message\NotificationSweepMessage;
use App\Service\ReminderProcessor;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ReminderSweepHandler
{
    public function __construct(private ReminderProcessor $processor)
    {
    }

    public function __invoke(NotificationSweepMessage $message): void
    {
        $this->processor->sweep(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }
}
