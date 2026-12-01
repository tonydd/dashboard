<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

class NotificationQueue
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * The caller owns the transaction, including target selection and any source state changes.
     *
     * @param list<int> $deviceIds
     */
    public function enqueue(string $key, string $source, string $title, string $message, array $deviceIds, string $url = '/tablet'): int
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Notifications must be enqueued in a transaction.');
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $date = $now->format('Y-m-d H:i:s');
        $this->connection->insert('notification_occurrence', [
            'occurrence_key' => $key,
            'source_type' => $source,
            'title' => $title,
            'message' => $message,
            'url' => $url,
            'created_at' => $date,
        ]);
        $occurrenceId = (int) $this->connection->lastInsertId();
        foreach (array_unique($deviceIds) as $deviceId) {
            $this->connection->insert('notification_delivery', [
                'occurrence_id' => $occurrenceId,
                'device_id' => $deviceId,
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => $date,
            ]);
        }

        return $occurrenceId;
    }
}
