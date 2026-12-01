<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

final readonly class ReminderManager
{
    public function __construct(private Connection $connection, private ReminderSchedule $schedule)
    {
    }

    public function prepare(array $data, \DateTimeImmutable $now): array
    {
        $allowed = ['title', 'message', 'targetAll', 'targets', 'mode', 'start', 'end', 'cron', 'guided', 'enabled'];
        if (array_diff(array_keys($data), $allowed)
            || !self::validText($data['title'] ?? null, 120, false)
            || !self::validText($data['message'] ?? null, 1024, true)
            || !is_bool($data['targetAll'] ?? null) || !is_bool($data['enabled'] ?? null)
            || !is_array($data['targets'] ?? null) || !array_is_list($data['targets'])
            || count($data['targets']) > 100 || !is_string($data['start'] ?? null)
            || !is_string($data['mode'] ?? null)) {
            throw new \InvalidArgumentException('Données du rappel invalides.');
        }
        foreach ($data['targets'] as $target) {
            if (!is_int($target) || $target < 1) {
                throw new \InvalidArgumentException('Sélection d’appareils invalide.');
            }
        }
        $targets = array_values(array_unique($data['targets']));
        if (!$data['targetAll'] && $targets === []) {
            throw new \InvalidArgumentException('Sélectionnez au moins un appareil.');
        }
        if ($data['targetAll']) {
            $targets = [];
        }
        $start = $this->schedule->localDate($data['start']);
        $endValue = $data['end'] ?? '';
        if (!is_string($endValue)) {
            throw new \InvalidArgumentException('Date de fin invalide.');
        }
        $end = $endValue === '' ? null : $this->schedule->localDate($endValue);
        $mode = $data['mode'];
        $cron = null;
        $guided = null;
        if ($mode === 'once') {
            if ($start <= $now) {
                throw new \InvalidArgumentException('La date du rappel doit être future.');
            }
            if ($end !== null) {
                throw new \InvalidArgumentException('Un rappel unique ne possède pas de date de fin.');
            }
            $next = $start;
        } elseif ($mode === 'guided' || $mode === 'cron') {
            if ($mode === 'guided') {
                $guided = $data['guided'] ?? null;
                $cron = $this->guidedCron($guided);
            } else {
                $cron = $data['cron'] ?? null;
                if (!is_string($cron)) {
                    throw new \InvalidArgumentException('Expression cron invalide.');
                }
                $cron = trim($cron);
            }
            if ($end !== null && $end < $start) {
                throw new \InvalidArgumentException('La date de fin précède le début.');
            }
            $after = max($start->modify('-1 second'), $now);
            $next = $this->schedule->next($cron, $after, $end);
            if ($next === null) {
                throw new \InvalidArgumentException('Aucune échéance avant la date de fin.');
            }
        } else {
            throw new \InvalidArgumentException('Type de rappel invalide.');
        }

        return [
            'title' => trim($data['title']), 'message' => trim($data['message']),
            'targetAll' => $data['targetAll'], 'targets' => $targets, 'enabled' => $data['enabled'],
            'next' => $next, 'end' => $end, 'cron' => $cron,
            'recurrence' => ['mode' => $mode, 'start' => $data['start'], 'end' => $endValue, 'guided' => $guided],
        ];
    }

    public function save(?int $id, array $prepared, \DateTimeImmutable $now): int
    {
        $this->connection->beginTransaction();
        try {
            if ($id !== null && $this->connection->fetchOne('SELECT id FROM notification_reminder WHERE id = ? FOR UPDATE', [$id]) === false) {
                throw new \OutOfBoundsException('Rappel introuvable.');
            }
            foreach ($prepared['targets'] as $target) {
                if ($this->connection->fetchOne('SELECT id FROM push_device WHERE id = ? FOR UPDATE', [$target]) === false) {
                    throw new \InvalidArgumentException('Appareil sélectionné introuvable.');
                }
            }
            $values = [
                'title' => $prepared['title'], 'message' => $prepared['message'],
                'enabled' => (int) $prepared['enabled'], 'target_all' => (int) $prepared['targetAll'],
                'next_due_at' => $prepared['next']->format('Y-m-d H:i:s'), 'cron_expression' => $prepared['cron'],
                'recurrence' => json_encode($prepared['recurrence'], JSON_THROW_ON_ERROR),
                'ends_at' => $prepared['end']?->format('Y-m-d H:i:s'), 'status' => null,
                'updated_at' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ];
            if ($id === null) {
                $values['created_at'] = $values['updated_at'];
                $this->connection->insert('notification_reminder', $values);
                $id = (int) $this->connection->lastInsertId();
            } else {
                $this->connection->update('notification_reminder', $values, ['id' => $id]);
                $this->connection->delete('notification_reminder_target', ['notification_reminder_id' => $id]);
            }
            foreach ($prepared['targets'] as $target) {
                $this->connection->insert('notification_reminder_target', ['notification_reminder_id' => $id, 'push_device_id' => $target]);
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

    private static function validText(mixed $value, int $maxBytes, bool $multiline): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= $maxBytes
            && mb_check_encoding($value, 'UTF-8')
            && !preg_match($multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/', $value);
    }

    private function guidedCron(mixed $guided): string
    {
        if (!is_array($guided) || array_diff(array_keys($guided), ['frequency', 'interval', 'hour', 'minute', 'day', 'month', 'weekdays'])
            || !is_string($guided['frequency'] ?? null)) {
            throw new \InvalidArgumentException('Récurrence guidée invalide.');
        }
        $number = static function (mixed $value, int $min, int $max): int {
            if (!is_int($value) || $value < $min || $value > $max) {
                throw new \InvalidArgumentException('Valeur de récurrence invalide.');
            }
            return $value;
        };
        $frequency = $guided['frequency'];
        if ($frequency === 'interval') {
            $interval = $number($guided['interval'] ?? null, 1, 59);
            if (60 % $interval !== 0) {
                throw new \InvalidArgumentException('L’intervalle doit diviser 60 minutes.');
            }
            return "*/$interval * * * *";
        }
        $hour = $number($guided['hour'] ?? null, 0, 23);
        $minute = $number($guided['minute'] ?? null, 0, 59);
        if ($frequency === 'daily') {
            return "$minute $hour * * *";
        }
        if ($frequency === 'weekly') {
            $weekdays = $guided['weekdays'] ?? null;
            if (!is_array($weekdays) || !array_is_list($weekdays) || $weekdays === [] || count($weekdays) > 7) {
                throw new \InvalidArgumentException('Sélectionnez les jours de la semaine.');
            }
            foreach ($weekdays as $weekday) {
                $number($weekday, 0, 6);
            }
            return "$minute $hour * * ".implode(',', array_unique($weekdays));
        }
        $day = $number($guided['day'] ?? null, 1, 31);
        if ($frequency === 'monthly') {
            $interval = $number($guided['interval'] ?? null, 1, 12);
            if (12 % $interval !== 0) {
                throw new \InvalidArgumentException('L’intervalle doit diviser 12 mois.');
            }
            return "$minute $hour $day */$interval *";
        }
        if ($frequency === 'yearly') {
            $month = $number($guided['month'] ?? null, 1, 12);
            return "$minute $hour $day $month *";
        }
        throw new \InvalidArgumentException('Fréquence invalide.');
    }
}
