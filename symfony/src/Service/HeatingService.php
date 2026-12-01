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
     * Wiser heating actuators report a cumulative delivered-energy counter in
     * kWh as sensor.<room>_wiser_heatingactuator_energie_fournie[_N]; several
     * actuators can serve the same room and their counters are summed.
     */
    private const ENERGY_SENSOR_PATTERN = '/^sensor\.(?<room>.+)_wiser_heatingactuator_energie_fournie(?:_(?<index>\d+))?$/';

    /**
     * Wiser room thermostats report relative humidity as
     * sensor.<room>_wiser_room_humidite (%); one sensor per room, matched to
     * the climate entity through the same room slug.
     */
    private const HUMIDITY_SENSOR_PATTERN = '/^sensor\.(?<room>.+)_wiser_room_humidite$/';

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
            'actuators' => $this->buildActuators($states, $rooms),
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
                'energyKwh' => $row->getEnergyKwh(),
            ], $rows);

            // Cumulative counters only go up (a sensor reset or replacement
            // yields null/missing samples), so consumption is the sum of the
            // positive increases between consecutive known samples.
            $consumedKwh = 0.0;
            $previousEnergy = null;
            foreach ($points as $point) {
                $energy = $point['energyKwh'];
                if ($energy === null) {
                    continue;
                }
                if ($previousEnergy !== null && $energy > $previousEnergy) {
                    $consumedKwh += $energy - $previousEnergy;
                }
                $previousEnergy = $energy;
            }
            $consumedKwh = round($consumedKwh, 2);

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
                    'energyKwh' => $last->getEnergyKwh(),
                    'consumedKwh' => $consumedKwh,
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
                && $previous->getEnergyKwh() === $room['energyKwh']
            ) {
                continue;
            }

            $stat = (new HeatingStat($entityId, $now))
                ->setTemperature($room['temperature'])
                ->setSetpoint($room['setpoint'])
                ->setHvacMode($room['hvacMode'])
                ->setHvacAction($room['hvacAction'])
                ->setEnergyKwh($room['energyKwh']);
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
        $energyByRoom = $this->energyByRoomSlug($states);
        $humidityByRoom = $this->humidityByRoomSlug($states);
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

            // The Wiser integration gives every climate entity the same generic
            // friendly_name ("Wiser Room Chauffage"); the room name chosen in
            // the Wiser app lives in the "name" attribute instead.
            $name = null;
            if (is_string($attributes['name'] ?? null) && $attributes['name'] !== '') {
                $name = $attributes['name'];
            } elseif (is_string($attributes['friendly_name'] ?? null) && $attributes['friendly_name'] !== '') {
                $name = $attributes['friendly_name'];
            }
            $name = $name !== null ? $this->ucfirst($name) : $entityId;

            $rooms[] = [
                'entityId' => $entityId,
                'name' => $name,
                'temperature' => $this->numericOrNull($attributes['current_temperature'] ?? null),
                'setpoint' => $this->numericOrNull($attributes['temperature'] ?? null),
                'hvacMode' => is_string($attributes['hvac_mode'] ?? null) ? $attributes['hvac_mode'] : null,
                'hvacAction' => is_string($attributes['hvac_action'] ?? null) ? $attributes['hvac_action'] : null,
                'heating' => ($attributes['hvac_action'] ?? null) === 'heating',
                'energyKwh' => $this->energyForClimateEntity($entityId, $energyByRoom),
                'humidity' => $this->roomValueForClimateEntity($entityId, $humidityByRoom),
                'updatedAt' => is_string($state['last_updated'] ?? null) ? $state['last_updated'] : null,
            ];
        }

        usort($rooms, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $rooms;
    }

    /**
     * Relative humidity (%) per Wiser room slug, e.g. "salon" for
     * sensor.salon_wiser_room_humidite.
     *
     * @param array<int, array<string, mixed>> $states
     * @return array<string, float>
     */
    private function humidityByRoomSlug(array $states): array
    {
        $humidity = [];
        foreach ($states as $state) {
            $entityId = $state['entity_id'] ?? null;
            if (!is_string($entityId) || preg_match(self::HUMIDITY_SENSOR_PATTERN, $entityId, $matches) !== 1) {
                continue;
            }
            $value = $this->numericOrNull($state['state'] ?? null);
            if ($value === null) {
                continue;
            }
            $humidity[$matches['room']] = $value;
        }

        return $humidity;
    }

    /**
     * Summed delivered energy (kWh) per Wiser room slug, e.g. "salon" for
     * sensor.salon_wiser_heatingactuator_energie_fournie_2.
     *
     * @param array<int, array<string, mixed>> $states
     * @return array<string, float>
     */
    private function energyByRoomSlug(array $states): array
    {
        $energy = [];
        foreach ($states as $state) {
            $entityId = $state['entity_id'] ?? null;
            if (!is_string($entityId) || preg_match(self::ENERGY_SENSOR_PATTERN, $entityId, $matches) !== 1) {
                continue;
            }
            $value = $this->numericOrNull($state['state'] ?? null);
            if ($value === null) {
                continue;
            }
            $room = $matches['room'];
            $energy[$room] = ($energy[$room] ?? 0) + $value;
        }

        return $energy;
    }

    /**
     * Energy of the Wiser room a climate entity belongs to, matched through
     * the shared room slug (climate.<room>_wiser_room... vs
     * sensor.<room>_wiser_heatingactuator...).
     *
     * @param array<string, float> $energyByRoom
     */
    private function energyForClimateEntity(string $entityId, array $energyByRoom): ?float
    {
        if ($energyByRoom === []) {
            return null;
        }

        $room = $this->roomSlugForClimateEntity($entityId);
        if ($room === null) {
            return null;
        }

        return $energyByRoom[$room] ?? null;
    }

    /**
     * Wiser room slug shared by a climate entity and its room sensors, e.g.
     * "salon" for climate.salon_wiser_room_chauffage.
     */
    private function roomSlugForClimateEntity(string $entityId): ?string
    {
        if (preg_match('/^climate\.(?<room>.+?)_wiser_room/', $entityId, $matches) !== 1) {
            return null;
        }

        return $matches['room'];
    }

    /**
     * Value of a per-room Wiser sensor map for the room a climate entity
     * belongs to.
     *
     * @param array<string, float> $valuesByRoom
     */
    private function roomValueForClimateEntity(string $entityId, array $valuesByRoom): ?float
    {
        if ($valuesByRoom === []) {
            return null;
        }

        $room = $this->roomSlugForClimateEntity($entityId);
        if ($room === null) {
            return null;
        }

        return $valuesByRoom[$room] ?? null;
    }

    /**
     * One entry per heating actuator energy counter, named after its room
     * (from the climate entities) and numbered when a room has several
     * actuators. This is the "since commissioning" hardware counter, consumed
     * by the /heating page per-actuator totals.
     *
     * @param array<int, array<string, mixed>> $states
     * @param array<int, array<string, mixed>> $rooms normalized rooms from buildRooms()
     * @return array<int, array<string, mixed>>
     */
    private function buildActuators(array $states, array $rooms): array
    {
        // Room names by Wiser slug, so actuators are labelled like the rooms.
        $namesBySlug = [];
        foreach ($states as $state) {
            $entityId = $state['entity_id'] ?? null;
            if (!is_string($entityId)) {
                continue;
            }
            $slug = $this->roomSlugForClimateEntity($entityId);
            $name = is_array($state['attributes'] ?? null) && is_string($state['attributes']['name'] ?? null)
                ? $state['attributes']['name']
                : null;
            if ($slug !== null && $name !== null && $name !== '') {
                $namesBySlug[$slug] = $this->ucfirst($name);
            }
        }

        $actuators = [];
        foreach ($states as $state) {
            $entityId = $state['entity_id'] ?? null;
            if (!is_string($entityId) || preg_match(self::ENERGY_SENSOR_PATTERN, $entityId, $matches) !== 1) {
                continue;
            }
            $value = $this->numericOrNull($state['state'] ?? null);
            if ($value === null) {
                continue;
            }
            $slug = $matches['room'];
            $index = isset($matches['index']) ? (int) $matches['index'] : 1;
            $actuators[] = [
                'entityId' => $entityId,
                'room' => $namesBySlug[$slug] ?? $this->ucfirst($slug),
                'index' => $index,
                'energyKwh' => $value,
            ];
        }

        usort($actuators, static fn (array $a, array $b): int => [$a['room'], $a['index']] <=> [$b['room'], $b['index']]);

        return $actuators;
    }

    private function ucfirst(string $name): string
    {
        if ($name === '') {
            return $name;
        }

        return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    private function numericOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
