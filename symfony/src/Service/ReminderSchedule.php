<?php

namespace App\Service;

use Cron\CronExpression;

/**
 * Cron expressions describe local wall-clock minutes, not elapsed durations.
 */
final class ReminderSchedule
{
    private readonly \DateTimeZone $timezone;
    private readonly \DateTimeZone $utc;

    public function __construct(string $appTimezone)
    {
        $this->timezone = new \DateTimeZone($appTimezone);
        $this->utc = new \DateTimeZone('UTC');
    }

    public function validateCron(string $expression): void
    {
        if (strlen($expression) > 120 || !preg_match('/\A[0-9*,\/\- ]+\z/', $expression)
            || count(preg_split('/ +/', trim($expression))) !== 5
            || !CronExpression::isValidExpression($expression)) {
            throw new \InvalidArgumentException('Expression cron invalide.');
        }
    }

    public function localDate(string $value): \DateTimeImmutable
    {
        $wall = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $this->utc);
        if ($wall === false || $wall->format('Y-m-d\TH:i') !== $value) {
            throw new \InvalidArgumentException('Date ou heure invalide.');
        }

        return $this->firstInstantForWallTime($wall)
            ?? throw new \InvalidArgumentException('Cette heure locale n’existe pas.');
    }

    public function formatLocal(\DateTimeImmutable $date): string
    {
        return $date->setTimezone($this->timezone)->format('Y-m-d\TH:i');
    }

    public function next(string $expression, \DateTimeImmutable $after, ?\DateTimeImmutable $endsAt = null): ?\DateTimeImmutable
    {
        $this->validateCron($expression);
        $cron = new CronExpression($expression);
        $local = $after->setTimezone($this->timezone);
        $wall = new \DateTimeImmutable($local->format('Y-m-d H:i:00'), $this->utc);

        for ($i = 0; $i < 10000; ++$i) {
            try {
                $wall = \DateTimeImmutable::createFromMutable($cron->getNextRunDate($wall, 0, $i === 0, 'UTC'));
            } catch (\RuntimeException $exception) {
                throw new \InvalidArgumentException('Expression cron sans échéance calculable.', 0, $exception);
            }
            $candidate = $this->firstInstantForWallTime($wall);
            if ($candidate === null || $candidate <= $after) {
                continue;
            }

            return $endsAt !== null && $candidate > $endsAt ? null : $candidate;
        }

        throw new \InvalidArgumentException('Expression cron sans échéance calculable.');
    }

    public function previous(string $expression, \DateTimeImmutable $at, \DateTimeImmutable $notBefore): ?\DateTimeImmutable
    {
        $this->validateCron($expression);
        $cron = new CronExpression($expression);
        $local = $at->setTimezone($this->timezone);
        $wall = new \DateTimeImmutable($local->format('Y-m-d H:i:00'), $this->utc);
        $transitions = $this->timezone->getTransitions($at->getTimestamp() - 172800, $at->getTimestamp() + 172800);
        if ($transitions !== false) {
            $previousOffset = $transitions[0]['offset'];
            foreach (array_slice($transitions, 1) as $transition) {
                $overlap = $previousOffset - $transition['offset'];
                if ($overlap > 0 && $at->getTimestamp() >= $transition['ts'] && $at->getTimestamp() < $transition['ts'] + $overlap) {
                    $wall = $wall->modify("+$overlap seconds");
                    break;
                }
                $previousOffset = $transition['offset'];
            }
        }
        for ($i = 0; $i < 10000; ++$i) {
            try {
                $wall = \DateTimeImmutable::createFromMutable($cron->getPreviousRunDate($wall, 0, $i === 0, 'UTC'));
            } catch (\RuntimeException $exception) {
                throw new \InvalidArgumentException('Expression cron sans échéance calculable.', 0, $exception);
            }
            $candidate = $this->firstInstantForWallTime($wall);
            if ($candidate === null || $candidate > $at) {
                continue;
            }

            return $candidate < $notBefore ? null : $candidate;
        }
        throw new \InvalidArgumentException('Expression cron sans échéance calculable.');
    }

    /**
     * Resolve a local minute to its first instant; nonexistent minutes are skipped.
     */
    private function firstInstantForWallTime(\DateTimeImmutable $wall): ?\DateTimeImmutable
    {
        $timestamp = $wall->getTimestamp();
        $transitions = $this->timezone->getTransitions($timestamp - 172800, $timestamp + 172800);
        $offsets = $transitions === false
            ? [$this->timezone->getOffset($wall)]
            : array_unique(array_column($transitions, 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $instant = (new \DateTimeImmutable('@'.($timestamp - $offset)))->setTimezone($this->utc);
            if ($instant->setTimezone($this->timezone)->format('Y-m-d H:i') === $wall->format('Y-m-d H:i')) {
                $matches[] = $instant;
            }
        }
        if ($matches === []) {
            return null;
        }
        usort($matches, static fn (\DateTimeImmutable $a, \DateTimeImmutable $b): int => $a <=> $b);

        return $matches[0];
    }
}
