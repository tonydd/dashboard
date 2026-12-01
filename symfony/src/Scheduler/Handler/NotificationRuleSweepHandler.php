<?php

namespace App\Scheduler\Handler;

use App\Scheduler\Message\NotificationSweepMessage;
use App\Service\NotificationRuleProcessor;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class NotificationRuleSweepHandler
{
    public function __construct(private NotificationRuleProcessor $processor)
    {
    }

    public function __invoke(NotificationSweepMessage $message): void
    {
        $this->processor->sweep(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }
}
