<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

final readonly class NotificationRuleManager
{
    public function __construct(private Connection $connection, private NotificationSources $sources)
    {
    }

    public function prepare(array $data): array
    {
        $allowed = ['name', 'title', 'message', 'source', 'condition', 'repeatIntervalSeconds', 'enabled', 'targetAll', 'targets'];
        if (array_diff(array_keys($data), $allowed)
            || !$this->validText($data['name'] ?? null, 120, false)
            || !$this->validText($data['title'] ?? null, 120, false)
            || !$this->validText($data['message'] ?? null, 1024, true)
            || !is_string($data['source'] ?? null)
            || !is_bool($data['enabled'] ?? null) || !is_bool($data['targetAll'] ?? null)
            || !is_array($data['targets'] ?? null) || !array_is_list($data['targets']) || count($data['targets']) > 100) {
            throw new \InvalidArgumentException('Données de la règle invalides.');
        }
        foreach ($data['targets'] as $target) {
            if (!is_int($target) || $target < 1) {
                throw new \InvalidArgumentException('Sélection d’appareils invalide.');
            }
        }
        $targets = $data['targetAll'] ? [] : array_values(array_unique($data['targets']));
        if (!$data['targetAll'] && $targets === []) {
            throw new \InvalidArgumentException('Sélectionnez au moins un appareil.');
        }
        $definition = $this->sources->definitions()[$data['source']] ?? null;
        $condition = $data['condition'] ?? null;
        if ($definition === null || !is_array($condition) || array_is_list($condition)
            || array_diff(array_keys($condition), ['operator', 'threshold', 'parameter'])
            || !is_string($condition['operator'] ?? null)
            || !in_array($condition['operator'], $definition['operators'], true)
            || !array_key_exists('threshold', $condition)) {
            throw new \InvalidArgumentException('Condition invalide.');
        }
        $threshold = $condition['threshold'];
        if (($definition['type'] ?? 'number') === 'boolean' ? !is_bool($threshold)
            : ((!is_int($threshold) && !is_float($threshold)) || !is_finite((float) $threshold))) {
            throw new \InvalidArgumentException('Seuil invalide.');
        }
        $parameter = $condition['parameter'] ?? null;
        if (isset($definition['parameters'])) {
            if (!is_string($parameter) || !array_key_exists($parameter, $definition['parameters'])) {
                throw new \InvalidArgumentException('Paramètre de source invalide ou indisponible.');
            }
        } elseif ($parameter !== null) {
            throw new \InvalidArgumentException('Paramètre de source inattendu.');
        }
        $repeat = $data['repeatIntervalSeconds'] ?? null;
        if ($repeat !== null && (!is_int($repeat) || $repeat < 60 || $repeat > 2592000)) {
            throw new \InvalidArgumentException('Intervalle de répétition invalide.');
        }
        return [
            'name' => trim($data['name']), 'title' => trim($data['title']), 'message' => trim($data['message']),
            'source' => $data['source'], 'condition' => ['operator' => $condition['operator'], 'threshold' => $threshold, 'parameter' => $parameter],
            'repeat' => $repeat, 'enabled' => $data['enabled'], 'targetAll' => $data['targetAll'], 'targets' => $targets,
        ];
    }

    public function save(?int $id, array $data, \DateTimeImmutable $now): int
    {
        $this->connection->beginTransaction();
        try {
            $row = $id === null ? null : $this->connection->fetchAssociative('SELECT * FROM notification_rule WHERE id = ? FOR UPDATE', [$id]);
            if ($row === false) {
                throw new \OutOfBoundsException('Règle introuvable.');
            }
            foreach ($data['targets'] as $target) {
                if ($this->connection->fetchOne('SELECT id FROM push_device WHERE id = ? FOR UPDATE', [$target]) === false) {
                    throw new \InvalidArgumentException('Appareil sélectionné introuvable.');
                }
            }
            $timestamp = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $values = [
                'name' => $data['name'], 'title' => $data['title'], 'message' => $data['message'],
                'source' => $data['source'], '`condition`' => json_encode($data['condition'], JSON_THROW_ON_ERROR),
                'enabled' => (int) $data['enabled'], 'target_all' => (int) $data['targetAll'],
                'repeat_interval_seconds' => $data['repeat'], 'updated_at' => $timestamp,
            ];
            if ($row === null || $row['source'] !== $data['source']
                || json_decode($row['condition'], true, 16, JSON_THROW_ON_ERROR) != $data['condition']
                || (!(bool) $row['enabled'] && $data['enabled'])) {
                $values += ['previous_match' => null, 'previous_subject' => null, 'last_sent_at' => null];
            }
            if ($id === null) {
                $values['created_at'] = $timestamp;
                $this->connection->insert('notification_rule', $values);
                $id = (int) $this->connection->lastInsertId();
            } else {
                $this->connection->update('notification_rule', $values, ['id' => $id]);
                $this->connection->delete('notification_rule_target', ['notification_rule_id' => $id]);
            }
            foreach ($data['targets'] as $target) {
                $this->connection->insert('notification_rule_target', ['notification_rule_id' => $id, 'push_device_id' => $target]);
            }
            $this->connection->commit();
            return $id;
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    private function validText(mixed $value, int $maxBytes, bool $multiline): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= $maxBytes
            && mb_check_encoding($value, 'UTF-8')
            && !preg_match($multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/', $value);
    }
}
