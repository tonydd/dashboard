<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

final readonly class ReminderProcessor
{
    public function __construct(
        private Connection $connection,
        private NotificationQueue $queue,
        private ReminderSchedule $schedule,
        private LoggerInterface $logger,
    ) {
    }

    public function sweep(\DateTimeImmutable $now): void
    {
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM notification_reminder WHERE enabled = 1 AND next_due_at <= ? ORDER BY next_due_at, id LIMIT 100',
            [$now->format('Y-m-d H:i:s')],
        );
        foreach ($ids as $id) {
            $this->process((int) $id, $now);
        }
    }

    private function process(int $id, \DateTimeImmutable $now): void
    {
        $this->connection->beginTransaction();
        try {
            $row = $this->connection->fetchAssociative('SELECT * FROM notification_reminder WHERE id = ? FOR UPDATE', [$id]);
            if ($row === false || !(bool) $row['enabled'] || $row['next_due_at'] === null
                || $row['next_due_at'] > $now->format('Y-m-d H:i:s')) {
                $this->connection->commit();
                return;
            }
            $utc = new \DateTimeZone('UTC');
            $due = new \DateTimeImmutable($row['next_due_at'], $utc);
            $cutoff = $now->modify('-24 hours');
            $cron = $row['cron_expression'];
            $ends = $row['ends_at'] === null ? null : new \DateTimeImmutable($row['ends_at'], $utc);
            $missed = $due < $cutoff;
            $latest = null;
            $next = null;
            try {
                if ($cron === null) {
                    $latest = $missed ? null : $due;
                } else {
                    $latest = $this->schedule->previous($cron, $ends !== null && $ends < $now ? $ends : $now, max($due, $cutoff));
                    $next = $ends !== null && $ends <= $now ? null : $this->schedule->next($cron, $now, $ends);
                    if ($latest === null && !$missed) {
                        throw new \InvalidArgumentException('Échéance incompatible avec la récurrence.');
                    }
                }
            } catch (\InvalidArgumentException) {
                $this->connection->update('notification_reminder', [
                    'enabled' => 0, 'next_due_at' => null, 'status' => 'configuration_error',
                    'updated_at' => $now->format('Y-m-d H:i:s'),
                ], ['id' => $id]);
                $this->connection->commit();
                $this->logger->error('Invalid reminder schedule.', ['reminder_id' => $id]);
                return;
            }
            $status = $missed ? 'expired' : 'sent';
            if ($latest !== null) {
                $sql = (bool) $row['target_all']
                    ? 'SELECT id FROM push_device WHERE active = 1 ORDER BY id FOR UPDATE'
                    : 'SELECT d.id FROM push_device d INNER JOIN notification_reminder_target t ON t.push_device_id = d.id WHERE t.notification_reminder_id = ? AND d.active = 1 ORDER BY d.id FOR UPDATE';
                $targets = array_map('intval', $this->connection->fetchFirstColumn($sql, (bool) $row['target_all'] ? [] : [$id]));
                if ($targets === []) {
                    $status = $missed ? 'expired_no_targets' : 'no_targets';
                } else {
                    $key = hash('sha256', 'reminder:'.$id.':'.$latest->format('Y-m-d H:i:s'));
                    $this->queue->enqueue($key, 'reminder', $row['title'], $row['message'], $targets);
                }
            }
            $this->connection->update('notification_reminder', [
                'enabled' => $next !== null ? 1 : 0,
                'next_due_at' => $next?->format('Y-m-d H:i:s'),
                'status' => $status,
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ], ['id' => $id]);
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }
}
