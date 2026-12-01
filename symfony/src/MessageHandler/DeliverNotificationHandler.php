<?php

namespace App\MessageHandler;

use App\Message\DeliverNotification;
use App\Service\NotificationDeliveryProcessor;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class DeliverNotificationHandler
{
    public function __construct(private NotificationDeliveryProcessor $processor)
    {
    }

    public function __invoke(DeliverNotification $message): void
    {
        $this->processor->process($message->deliveryId);
    }
}
