<?php

namespace App\Scheduler\Handler;

use App\Message\DeliverNotification;
use App\Scheduler\Message\NotificationSweepMessage;
use App\Service\NotificationDeliveryProcessor;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class NotificationSweepHandler
{
    public function __construct(private Connection $connection, private MessageBusInterface $bus)
    {
    }

    public function __invoke(NotificationSweepMessage $message): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $date = $now->format('Y-m-d H:i:s');
        $this->connection->executeStatement(
            "UPDATE notification_delivery SET status = 'failed', finished_at = ?, claim_token = NULL, claimed_until = NULL, error_code = 'attempts_exhausted' WHERE status = 'processing' AND claimed_until <= ? AND attempts >= ?",
            [$date, $date, NotificationDeliveryProcessor::MAX_ATTEMPTS],
        );
        $ids = $this->connection->fetchFirstColumn(
            "SELECT id FROM notification_delivery WHERE (status = 'pending' AND available_at <= ?) OR (status = 'processing' AND claimed_until <= ? AND attempts < ?) ORDER BY id LIMIT 100",
            [$date, $date, NotificationDeliveryProcessor::MAX_ATTEMPTS],
        );
        foreach ($ids as $id) {
            $this->bus->dispatch(new DeliverNotification((int) $id));
        }

        $cutoff = $now->modify('-7 days')->format('Y-m-d H:i:s');
        $this->connection->executeStatement("DELETE FROM notification_delivery WHERE status IN ('accepted', 'failed', 'expired', 'inactive') AND finished_at < ? LIMIT 500", [$cutoff]);
        $this->connection->executeStatement('DELETE FROM notification_occurrence WHERE created_at < ? AND NOT EXISTS (SELECT 1 FROM notification_delivery WHERE occurrence_id = notification_occurrence.id) LIMIT 500', [$cutoff]);
    }
}
