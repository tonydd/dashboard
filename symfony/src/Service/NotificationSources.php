<?php

namespace App\Service;

use App\Enum\FuelType;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

final readonly class NotificationSources
{
    public function __construct(
        private KeyValueRepository $keyValues,
        private LocalTransportService $transport,
        private WasteCollectionService $waste,
    ) {
    }

    public function definitions(): array
    {
        $numbers = ['lt', 'lte', 'eq', 'gte', 'gt'];
        $rooms = [];
        $heating = $this->keyValues->getValue(KeyValueKey::Heating);
        foreach (is_array($heating['rooms'] ?? null) ? $heating['rooms'] : [] as $room) {
            if (is_string($room['entityId'] ?? null) && is_string($room['name'] ?? null)) {
                $rooms[$room['entityId']] = $room['name'];
            }
        }

        return [
            'outdoor' => ['label' => 'Température extérieure', 'unit' => '°C', 'operators' => $numbers, 'maxAgeSeconds' => 1800],
            'room' => ['label' => 'Température par pièce', 'unit' => '°C', 'operators' => $numbers, 'maxAgeSeconds' => 300, 'parameters' => $rooms],
            'water_heater' => ['label' => 'Température du chauffe-eau', 'unit' => '°C', 'operators' => $numbers, 'maxAgeSeconds' => 900],
            'solar' => ['label' => 'Production solaire', 'unit' => 'W', 'operators' => $numbers, 'maxAgeSeconds' => 300],
            'train_delay' => ['label' => 'Retard du prochain train', 'unit' => 'min', 'operators' => $numbers, 'maxAgeSeconds' => 600],
            'train_cancelled' => ['label' => 'Suppression du prochain train', 'unit' => null, 'operators' => ['eq'], 'type' => 'boolean', 'maxAgeSeconds' => 600],
            'water_quality' => ['label' => 'Score de qualité de l’eau', 'unit' => '/10', 'operators' => $numbers, 'maxAgeSeconds' => 129600, 'maxSampleAgeSeconds' => 366 * 86400],
            'waste' => ['label' => 'Jours avant collecte', 'unit' => 'jours', 'operators' => $numbers, 'maxAgeSeconds' => null, 'parameters' => ['household' => 'Ordures ménagères', 'recycling' => 'Recyclage']],
            'fuel' => ['label' => 'Prix du carburant', 'unit' => '€/L', 'operators' => $numbers, 'maxAgeSeconds' => 10800, 'parameters' => array_combine(array_column(FuelType::cases(), 'name'), array_column(FuelType::cases(), 'name'))],
            'camera_motion' => ['label' => 'Détection de mouvement', 'type' => 'boolean', 'unit' => null, 'operators' => ['eq'], 'maxAgeSeconds' => 120, 'parameters' => $this->cameraMotionParameters()],
        ];
    }

    /**
     * @return array{value: int|float|bool|null, observedAt: ?string, collectedAt: ?string, reason: ?string, subject: ?string}
     */
    public function read(string $source, ?string $parameter, \DateTimeImmutable $now): array
    {
        if ($source === 'train_delay' || $source === 'train_cancelled') {
            $data = $this->transport->departures($now);
            $train = $data['departures'][0] ?? null;
            $collected = $this->date($data['collectedAt'] ?? null);
            if (empty($data['available'])) {
                return $this->unavailable('unavailable');
            }
            if (!empty($data['stale']) || !$this->fresh($collected, $now, 600)) {
                return $this->unavailable('stale', $collected);
            }
            if (!is_array($train)) {
                return $this->unavailable('unavailable', $collected);
            }
            if (!empty($train['noRealtime'])) {
                return $this->unavailable('no_realtime', $collected);
            }
            $subject = hash('sha256', $train['number'].'|'.$train['scheduled']);
            return $this->available($source === 'train_delay' ? $train['delay'] / 60 : $train['cancelled'], $collected, $subject);
        }
        if ($source === 'waste') {
            if (!in_array($parameter, ['household', 'recycling'], true)) {
                return $this->unavailable('invalid_parameter');
            }
            $date = $this->waste->nextCollections($now)[$parameter] ?? null;
            if ($date === null) {
                return $this->unavailable('unavailable');
            }
            $zone = new \DateTimeZone('Europe/Paris');
            $today = new \DateTimeImmutable($now->setTimezone($zone)->format('Y-m-d'), $zone);
            $collection = new \DateTimeImmutable($date, $zone);
            return $this->available((int) $today->diff($collection)->format('%a'), $this->keyValues->getUpdatedAt(KeyValueKey::WasteCollections));
        }

        if ($source === 'camera_motion') {
            $snapshot = $this->keyValues->getSnapshot(KeyValueKey::CameraMotion);
            $data = $snapshot['value'] ?? null;
            if (!is_array($data) || $parameter === null || !isset($data[$parameter])) {
                return $this->unavailable('invalid_parameter');
            }
            $entry = $data[$parameter];
            if (!is_string($entry['detectedAt'] ?? null)) {
                return $this->unavailable('invalid_parameter');
            }
            $detectedAt = $this->date($entry['detectedAt']);
            if ($detectedAt === null || !$this->fresh($detectedAt, $now, 120)) {
                return $this->unavailable('stale', $detectedAt);
            }
            $subject = substr(hash('sha256', $parameter.'|'.$entry['detectedAt']), 0, 24);
            return $this->available(true, $detectedAt, $subject);
        }

        $key = match ($source) {
            'outdoor' => KeyValueKey::Weather,
            'room' => KeyValueKey::Heating,
            'water_heater' => KeyValueKey::Thermor,
            'solar' => KeyValueKey::Solar,
            'water_quality' => KeyValueKey::WaterQuality,
            'fuel' => KeyValueKey::Fuel,
            default => null,
        };
        if ($key === null) {
            return $this->unavailable('invalid_source');
        }
        $snapshot = $this->keyValues->getSnapshot($key);
        $data = $snapshot['value'];
        $updated = $snapshot['updatedAt'];
        if (!is_array($data) || $updated === null) {
            return $this->unavailable('unavailable');
        }
        $observed = \DateTimeImmutable::createFromInterface($updated);
        $limit = match ($source) {
            'outdoor' => 1800, 'room', 'solar' => 300, 'water_heater' => 900,
            'water_quality' => 129600, 'fuel' => 10800,
        };
        if (!$this->fresh($observed, $now, $limit)) {
            return $this->unavailable('stale', $observed, $updated);
        }
        $value = match ($source) {
            'outdoor' => $data['temperatureCelsius'] ?? null,
            'water_heater' => $data['waterTemperature'] ?? null,
            'solar' => ($data['available'] ?? true) === false ? null : ($data['production'] ?? null),
            'water_quality' => ($data['sampleCount'] ?? 0) > 0 ? ($data['score'] ?? null) : null,
            'fuel' => $parameter !== null && in_array($parameter, array_column(FuelType::cases(), 'name'), true) ? ($data[$parameter]['price'] ?? null) : null,
            'room' => $this->roomTemperature($data, $parameter),
        };
        if ($source === 'outdoor') {
            $observed = $this->date($data['observedAt'] ?? null);
            if (!$this->fresh($observed, $now, $limit)) {
                return $this->unavailable('stale', $observed, $updated);
            }
        }
        if ($source === 'water_quality') {
            $observed = $this->date($data['oldestSampleAt'] ?? null);
            if (!$this->fresh($observed, $now, 366 * 86400)) {
                return $this->unavailable('stale', $observed, $updated);
            }
        }
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            return $this->unavailable('unavailable', $observed, $updated);
        }
        return $this->available($value, $observed, collected: $updated);
    }

    private function cameraMotionParameters(): array
    {
        $snapshot = $this->keyValues->getSnapshot(KeyValueKey::CameraMotion);
        $data = $snapshot['value'] ?? null;
        $params = [];
        if (is_array($data)) {
            foreach (array_keys($data) as $camera) {
                if (is_string($camera)) {
                    $params[$camera] = $camera;
                }
            }
        }
        return $params;
    }

    private function roomTemperature(array $data, ?string $parameter): mixed
    {
        foreach (is_array($data['rooms'] ?? null) ? $data['rooms'] : [] as $room) {
            if (is_array($room) && ($room['entityId'] ?? null) === $parameter && $parameter !== null) {
                return $room['temperature'] ?? null;
            }
        }
        return null;
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\DateMalformedStringException) {
            return null;
        }
    }

    private function fresh(?\DateTimeInterface $date, \DateTimeImmutable $now, int $seconds): bool
    {
        return $date !== null && $date->getTimestamp() <= $now->getTimestamp()
            && $date->getTimestamp() >= $now->getTimestamp() - $seconds;
    }

    private function available(int|float|bool $value, ?\DateTimeInterface $at, ?string $subject = null, ?\DateTimeInterface $collected = null): array
    {
        return ['value' => $value, 'observedAt' => $at?->format(DATE_ATOM), 'collectedAt' => ($collected ?? $at)?->format(DATE_ATOM), 'reason' => null, 'subject' => $subject];
    }

    private function unavailable(string $reason, ?\DateTimeInterface $at = null, ?\DateTimeInterface $collected = null): array
    {
        return ['value' => null, 'observedAt' => $at?->format(DATE_ATOM), 'collectedAt' => ($collected ?? $at)?->format(DATE_ATOM), 'reason' => $reason, 'subject' => null];
    }
}
