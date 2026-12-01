<?php

namespace App\Service;

use App\Entity\HeatingStat;
use App\Enum\KeyValueKey;
use App\Repository\HeatingStatRepository;
use App\Repository\KeyValueRepository;

/**
 * Persists the Home Assistant entity states pushed by the local collector
 * (ha-collector). Two views are stored:
 *
 *  - KeyValueKey::Home: the raw trimmed states as pushed, one entry per
 *    entity. Future Home Assistant integrations are read from there without
 *    any collector change.
 *  - KeyValueKey::Heating: the normalized summary consumed by the tablet
 *    heating widget (one room per climate entity).
 */
final class HeatingService
{
    /**
     * Entity domains exported to the heating summary; the collector pushes
     * more domains and new ones can be added here without any collector
     * change.
     */
    private const HEATING_DOMAINS = ['climate'];

    /**
     * A history row is inserted when the room state changed since the last
     * sample, or at least this often so the charts stay continuous even when
     * nothing moves (Wiser rooms keep a stable temperature for hours).
     */
    private const HISTORY_SAMPLE_INTERVAL = 'PT15M';

    /**
     * History rows older than this are deleted on each recording pass; the
     * /heating page offers up to this range.
     */
    public const RETENTION_DAYS = 30;

    public function __construct(
        private readonly KeyValueRepository $keyValueRepository,
        private readonly HeatingStatRepository $heatingStatRepository,
        private readonly \Doctrine\ORM\EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $states Home Assistant state
     *                                                 objects as returned by
     *                                                 /api/states
     */
    public function recordStates(array $states): void
    {
        $updatedAt = (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);
        $rooms = $this->buildRooms($states);

        $this->keyValueRepository->setValue(KeyValueKey::Home, [
            'updatedAt' => $updatedAt,
            'states' => $states,
        ]);
        $this->keyValueRepository->setValue(KeyValueKey::Heating, [
            'updatedAt' => $updatedAt,
            'heatingRooms' => count(array_filter($rooms, static fn (array $room): bool => $room['heating'])),
            'rooms' => $rooms,
        ]);

        $this->recordHistory($rooms);
    }

    /**
     * Aggregated history for the /heating page: one series per climate
     * entity with summary statistics and chart points.
     *
     * @return array<string, mixed>
     */
    public function history(int $days = self::RETENTION_DAYS, ?\DateTimeImmutable $now = null): array
    {
        $days = max(1, min(self::RETENTION_DAYS, $days));
        $now ??= new \DateTimeImmutable();
        $since = $now->sub(new \DateInterval(sprintf('P%dD', $days)));

        $names = [];
        $snapshot = $this->keyValueRepository->getValue(KeyValueKey::Heating);
        if (is_array($snapshot['rooms'] ?? null)) {
            foreach ($snapshot['rooms'] as $room) {
                if (is_string($room['entityId'] ?? null) && is_string($room['name'] ?? null)) {
                    $names[$room['entityId']] = $room['name'];
                }
            }
        }

        $series = [];
        foreach ($this->heatingStatRepository->findSince($since) as $row) {
            $series[$row->getEntityId()][] = $row;
        }

        ksort($series);

        $rooms = [];
        foreach ($series as $entityId => $rows) {
            $temperatures = array_filter(
                array_map(static fn (HeatingStat $row): ?float => $row->getTemperature(), $rows),
                static fn (?float $temperature): bool => $temperature !== null,
            );
            $heatingCount = count(array_filter($rows, static fn (HeatingStat $row): bool => $row->isHeating()));

            $last = $rows[count($rows) - 1];

            $points = array_map(static fn (HeatingStat $row): array => [
                'ts' => $row->getTs()->format(\DateTimeInterface::ATOM),
                'temperature' => $row->getTemperature(),
                'setpoint' => $row->getSetpoint(),
                'heating' => $row->isHeating(),
            ], $rows);

            $rooms[] = [
                'entityId' => $entityId,
                'name' => $names[$entityId] ?? $entityId,
                'summary' => [
                    'currentTemp' => $last->getTemperature(),
                    'currentSetpoint' => $last->getSetpoint(),
                    'heating' => $last->isHeating(),
                    'hvacAction' => $last->getHvacAction(),
                    'minTemp' => $temperatures !== [] ? min($temperatures) : null,
                    'maxTemp' => $temperatures !== [] ? max($temperatures) : null,
                    'avgTemp' => $temperatures !== [] ? round(array_sum($temperatures) / count($temperatures), 1) : null,
                    // Share of samples with hvac_action=heating over the period.
                    'heatingPercent' => count($rows) > 0 ? round(100 * $heatingCount / count($rows), 1) : null,
                    'samples' => count($rows),
                ],
                'points' => $points,
            ];
        }

        return [
            'days' => $days,
            'retentionDays' => self::RETENTION_DAYS,
            'rooms' => $rooms,
        ];
    }

    /**
     * Persists a history sample per room when its state changed, or at most
     * HISTORY_SAMPLE_INTERVAL after the previous row, then prunes old rows.
     *
     * @param array<int, array<string, mixed>> $rooms normalized rooms from buildRooms()
     */
    private function recordHistory(array $rooms): void
    {
        $latest = $this->heatingStatRepository->findLatestPerEntity();
        $now = new \DateTimeImmutable();
        $minInterval = new \DateInterval(self::HISTORY_SAMPLE_INTERVAL);
        $inserted = false;

        foreach ($rooms as $room) {
            $entityId = $room['entityId'];
            $previous = $latest[$entityId] ?? null;
            if (
                $previous !== null
                && $previous->getTs() > $now->sub($minInterval)
                && $previous->getTemperature() === $room['temperature']
                && $previous->getSetpoint() === $room['setpoint']
                && $previous->getHvacMode() === $room['hvacMode']
                && $previous->getHvacAction() === $room['hvacAction']
            ) {
                continue;
            }

            $stat = (new HeatingStat($entityId, $now))
                ->setTemperature($room['temperature'])
                ->setSetpoint($room['setpoint'])
                ->setHvacMode($room['hvacMode'])
                ->setHvacAction($room['hvacAction']);
            $this->entityManager->persist($stat);
            $inserted = true;
        }

        if ($inserted) {
            $this->entityManager->flush();
            $this->heatingStatRepository->pruneOlderThan($now->sub(new \DateInterval(sprintf('P%dD', self::RETENTION_DAYS))));
        }
    }

    /**
     * @return array<int, array<string, mixed>> one summary entry per climate
     *                                         entity, sorted by room name
     */
    private function buildRooms(array $states): array
    {
        $rooms = [];
        foreach ($states as $state) {
            $entityId = $state['entity_id'] ?? null;
            if (!is_string($entityId)) {
                continue;
            }

            $domain = strstr($entityId, '.', true);
            if ($domain === false || !in_array($domain, self::HEATING_DOMAINS, true)) {
                continue;
            }

            $attributes = is_array($state['attributes'] ?? null) ? $state['attributes'] : [];

            $rooms[] = [
                'entityId' => $entityId,
                'name' => is_string($attributes['friendly_name'] ?? null) && $attributes['friendly_name'] !== ''
                    ? $attributes['friendly_name']
                    : $entityId,
                'temperature' => $this->numericOrNull($attributes['current_temperature'] ?? null),
                'setpoint' => $this->numericOrNull($attributes['temperature'] ?? null),
                'hvacMode' => is_string($attributes['hvac_mode'] ?? null) ? $attributes['hvac_mode'] : null,
                'hvacAction' => is_string($attributes['hvac_action'] ?? null) ? $attributes['hvac_action'] : null,
                'heating' => ($attributes['hvac_action'] ?? null) === 'heating',
                'updatedAt' => is_string($state['last_updated'] ?? null) ? $state['last_updated'] : null,
            ];
        }

        usort($rooms, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $rooms;
    }

    private function numericOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
