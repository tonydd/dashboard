<?php

namespace App\Service;

final class NotificationRuleEvaluator
{
    /**
     * An unavailable measurement leaves the rule untouched. A changed subject
     * represents a different event, even when both subjects match.
     *
     * @return array{match: ?bool, subject: ?string, notify: bool}
     */
    public function evaluate(
        int|float|bool|null $value,
        string $operator,
        int|float|bool $threshold,
        ?string $subject,
        ?bool $previousMatch,
        ?string $previousSubject,
        ?\DateTimeImmutable $lastSentAt,
        ?int $repeatIntervalSeconds,
        \DateTimeImmutable $now,
    ): array {
        if ($repeatIntervalSeconds !== null && $repeatIntervalSeconds < 1) {
            throw new \InvalidArgumentException('Invalid notification repeat interval.');
        }
        if (is_bool($threshold)) {
            if ($operator !== 'eq' || ($value !== null && !is_bool($value))) {
                throw new \InvalidArgumentException('Invalid boolean notification condition.');
            }
        } elseif (!is_finite((float) $threshold) || !in_array($operator, ['lt', 'lte', 'eq', 'gte', 'gt'], true)
            || ($value !== null && (is_bool($value) || !is_finite((float) $value)))) {
            throw new \InvalidArgumentException('Invalid numeric notification condition.');
        }
        if ($value === null) {
            return ['match' => $previousMatch, 'subject' => $previousSubject, 'notify' => false];
        }

        $matches = match ($operator) {
            'lt' => $value < $threshold,
            'lte' => $value <= $threshold,
            'eq' => $value == $threshold,
            'gte' => $value >= $threshold,
            'gt' => $value > $threshold,
        };
        $newMatch = $matches && ($previousMatch !== true || $subject !== $previousSubject);
        $repeatDue = $matches && !$newMatch && $repeatIntervalSeconds !== null
            && ($lastSentAt === null || $now->getTimestamp() - $lastSentAt->getTimestamp() >= $repeatIntervalSeconds);

        return ['match' => $matches, 'subject' => $subject, 'notify' => $newMatch || $repeatDue];
    }
}
