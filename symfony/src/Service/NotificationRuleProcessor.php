<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

final readonly class NotificationRuleProcessor
{
    public function __construct(
        private Connection $connection,
        private NotificationSources $sources,
        private NotificationRuleEvaluator $evaluator,
        private NotificationQueue $queue,
        private LoggerInterface $logger,
    ) {
    }

    public function sweep(\DateTimeImmutable $now): void
    {
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $ids = $this->connection->fetchFirstColumn('SELECT id FROM notification_rule WHERE enabled = 1 ORDER BY id');
        foreach ($ids as $id) {
            $this->process((int) $id, $now);
        }
    }

    private function process(int $id, \DateTimeImmutable $now): void
    {
        $this->connection->beginTransaction();
        try {
            $row = $this->connection->fetchAssociative('SELECT * FROM notification_rule WHERE id = ? FOR UPDATE', [$id]);
            if ($row === false || !(bool) $row['enabled']) {
                $this->connection->commit();
                return;
            }
            try {
                $condition = json_decode($row['condition'], true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($condition) || !is_string($condition['operator'] ?? null)
                    || !array_key_exists('threshold', $condition)
                    || (!is_int($condition['threshold']) && !is_float($condition['threshold']) && !is_bool($condition['threshold']))
                    || (isset($condition['parameter']) && !is_string($condition['parameter']))) {
                    throw new \InvalidArgumentException('Invalid condition.');
                }
                $measurement = $this->sources->read($row['source'], $condition['parameter'] ?? null, $now);
                $lastSent = $row['last_sent_at'] === null ? null : new \DateTimeImmutable($row['last_sent_at'], new \DateTimeZone('UTC'));
                $result = $this->evaluator->evaluate(
                    $measurement['value'], $condition['operator'], $condition['threshold'], $measurement['subject'],
                    $row['previous_match'] === null ? null : (bool) $row['previous_match'], $row['previous_subject'],
                    $lastSent, $row['repeat_interval_seconds'] === null ? null : (int) $row['repeat_interval_seconds'], $now,
                );
            } catch (\InvalidArgumentException | \JsonException) {
                $this->logger->error('Invalid notification rule configuration.', ['rule_id' => $id]);
                $this->connection->commit();
                return;
            }
            if ($measurement['value'] === null) {
                $this->connection->commit();
                return;
            }
            if ($result['notify']) {
                $sql = (bool) $row['target_all']
                    ? 'SELECT id FROM push_device WHERE active = 1 ORDER BY id FOR UPDATE'
                    : 'SELECT d.id FROM push_device d INNER JOIN notification_rule_target t ON t.push_device_id = d.id WHERE t.notification_rule_id = ? AND d.active = 1 ORDER BY d.id FOR UPDATE';
                $targets = array_map('intval', $this->connection->fetchFirstColumn($sql, (bool) $row['target_all'] ? [] : [$id]));
                if ($targets === []) {
                    $this->connection->commit();
                    return;
                }
                $this->queue->enqueue(hash('sha256', 'rule:'.$id.':'.bin2hex(random_bytes(32))), 'rule', $row['title'], $row['message'], $targets);
            }
            $this->connection->update('notification_rule', [
                'previous_match' => (int) $result['match'], 'previous_subject' => $result['subject'],
                'last_sent_at' => $result['notify'] ? $now->format('Y-m-d H:i:s') : $row['last_sent_at'],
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
