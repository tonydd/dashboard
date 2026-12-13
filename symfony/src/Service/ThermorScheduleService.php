<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

final readonly class ThermorScheduleService
{
    private const DAYS = [
        1 => 'monday',
        2 => 'tuesday',
        3 => 'wednesday',
        4 => 'thursday',
        5 => 'friday',
        6 => 'saturday',
        7 => 'sunday',
    ];

    // A refused reconciliation is retried at most every 15 min, the pace at
    // which the device itself publishes measurements.
    private const RETRY_COOLDOWN_SECONDS = 900;

    public function __construct(
        private KeyValueRepository $keyValueRepository,
        private string $appTimezone = 'Europe/Paris',
    ) {
    }

    public function isOffPeakAt(?\DateTimeImmutable $dateTime = null): bool
    {
        $dateTime = $this->now($dateTime);
        $day = self::DAYS[(int) $dateTime->format('N')];
        $currentMinute = ((int) $dateTime->format('G') * 60) + (int) $dateTime->format('i');

        foreach ($this->getSchedule()['days'][$day] as $period) {
            $startMinute = $this->timeToMinutes($period['start']);
            $endMinute = $this->timeToMinutes($period['end']);

            if ($currentMinute >= $startMinute && $currentMinute < $endMinute) {
                return true;
            }
        }

        return false;
    }

    /**
     * Human label ("aujourd'hui 02:00", "demain 00:00", "jeudi 00:00") of the
     * next off-peak period start strictly after $now, or null when none.
     */
    public function nextOffPeakLabel(?\DateTimeImmutable $now = null): ?string
    {
        $now = $this->now($now);
        $days = $this->getSchedule()['days'];
        $currentMinute = ((int) $now->format('G') * 60) + (int) $now->format('i');
        $names = [1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi', 5 => 'vendredi', 6 => 'samedi', 7 => 'dimanche'];

        for ($offset = 0; $offset <= 7; ++$offset) {
            $date = $now->modify(sprintf('+%d days', $offset));
            $dayNumber = (int) $date->format('N');
            $starts = array_map(fn (array $period): int => $this->timeToMinutes($period['start']), $days[self::DAYS[$dayNumber]]);
            sort($starts);
            foreach ($starts as $start) {
                if ($offset === 0 && $start <= $currentMinute) {
                    continue;
                }
                $time = sprintf('%02d:%02d', intdiv($start, 60), $start % 60);
                $day = match ($offset) {
                    0 => "aujourd'hui",
                    1 => 'demain',
                    default => $names[$dayNumber],
                };

                return $day.' '.$time;
            }
        }

        return null;
    }

    public function hasOffPeakStateChanged(bool $isOffPeak): bool
    {
        $value = $this->keyValueRepository->getValue(KeyValueKey::ThermorScheduleState);
        if ($value === null) {
            return true;
        }

        if (!is_array($value)
            || array_keys($value) !== ['isOffPeak']
            || !is_bool($value['isOffPeak'])
        ) {
            throw new \InvalidArgumentException('The stored Thermor schedule state is invalid.');
        }

        return $value['isOffPeak'] !== $isOffPeak;
    }

    public function rememberOffPeakState(bool $isOffPeak): void
    {
        $this->keyValueRepository->setValue(KeyValueKey::ThermorScheduleState, ['isOffPeak' => $isOffPeak]);
    }

    /**
     * A refused reconciliation must not be retried on every tick: one attempt
     * costs a setup read plus one call per command, and each refusal pushes the
     * shared backoff further (see ThermorApiRateLimiter::penalize()).
     */
    public function isReconcileDue(?\DateTimeImmutable $now = null): bool
    {
        $value = $this->keyValueRepository->getValue(KeyValueKey::ThermorScheduleRetry);
        if ($value === null) {
            return true;
        }

        if (!is_array($value)
            || array_keys($value) !== ['retryAfter']
            || !is_string($value['retryAfter'])
        ) {
            throw new \InvalidArgumentException('The stored Thermor schedule retry state is invalid.');
        }

        try {
            $retryAfter = new \DateTimeImmutable($value['retryAfter']);
        } catch (\Exception) {
            throw new \InvalidArgumentException('The stored Thermor schedule retry state is invalid.');
        }

        return $this->now($now) >= $retryAfter;
    }

    public function rememberReconcileFailure(?\DateTimeImmutable $now = null): void
    {
        $this->keyValueRepository->setValue(KeyValueKey::ThermorScheduleRetry, [
            'retryAfter' => $this->now($now)
                ->modify(sprintf('+%d seconds', self::RETRY_COOLDOWN_SECONDS))
                ->format(\DateTimeInterface::ATOM),
        ]);
    }

    public function getSchedule(): array
    {
        $schedule = $this->keyValueRepository->getValue(KeyValueKey::ThermorSchedule);
        if ($schedule === null) {
            $schedule = $this->defaultSchedule();
            $this->keyValueRepository->setValue(KeyValueKey::ThermorSchedule, $schedule);

            return $schedule;
        }

        if (!is_array($schedule)) {
            throw new \InvalidArgumentException('The stored Thermor schedule must be a JSON object.');
        }

        $this->validateSchedule($schedule);

        return $schedule;
    }

    /**
     * Validate and replace the off-peak schedule. Days are normalized in the
     * canonical order with list-indexed periods before persisting.
     */
    public function setSchedule(array $schedule): array
    {
        $this->validateSchedule($schedule);

        $normalized = ['days' => []];
        foreach (self::DAYS as $day) {
            $normalized['days'][$day] = array_values($schedule['days'][$day]);
        }

        $this->keyValueRepository->setValue(KeyValueKey::ThermorSchedule, $normalized);

        return $normalized;
    }

    private function now(?\DateTimeImmutable $now = null): \DateTimeImmutable
    {
        $timeZone = new \DateTimeZone($this->appTimezone);

        return ($now ?? new \DateTimeImmutable('now', $timeZone))->setTimezone($timeZone);
    }

    private function defaultSchedule(): array
    {
        return [
            'days' => array_fill_keys(
                self::DAYS,
                [['start' => '00:00', 'end' => '08:00']],
            ),
        ];
    }

    private function validateSchedule(array $schedule): void
    {
        if (array_keys($schedule) !== ['days'] || !is_array($schedule['days'])) {
            throw new \InvalidArgumentException('The Thermor schedule must contain a days object.');
        }

        $days = $schedule['days'];
        if (count($days) !== count(self::DAYS) || array_diff(array_values(self::DAYS), array_keys($days)) !== []) {
            throw new \InvalidArgumentException('The Thermor schedule must define all seven days.');
        }

        foreach (self::DAYS as $day) {
            $periods = $days[$day];
            if (!is_array($periods) || !array_is_list($periods)) {
                throw new \InvalidArgumentException(sprintf('The periods for %s must be a JSON list.', $day));
            }

            $previousEnd = -1;
            foreach ($periods as $period) {
                if (!is_array($period)
                    || count($period) !== 2
                    || !array_key_exists('start', $period)
                    || !array_key_exists('end', $period)
                    || !is_string($period['start'])
                    || !is_string($period['end'])
                ) {
                    throw new \InvalidArgumentException(sprintf('Each period for %s must define start and end times.', $day));
                }

                $start = $this->timeToMinutes($period['start']);
                $end = $this->timeToMinutes($period['end']);
                if ($start >= $end) {
                    throw new \InvalidArgumentException(sprintf('Each period for %s must end after it starts.', $day));
                }
                if ($start < $previousEnd) {
                    throw new \InvalidArgumentException(sprintf('The periods for %s must not overlap or be out of order.', $day));
                }

                $previousEnd = $end;
            }
        }
    }

    private function timeToMinutes(string $time): int
    {
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid schedule time "%s"; expected HH:MM.', $time));
        }

        [$hour, $minute] = array_map('intval', explode(':', $time));

        return ($hour * 60) + $minute;
    }
}
