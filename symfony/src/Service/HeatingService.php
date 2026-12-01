<?php

namespace App\Service;

use App\Enum\KeyValueKey;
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

    public function __construct(
        private readonly KeyValueRepository $keyValueRepository,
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
