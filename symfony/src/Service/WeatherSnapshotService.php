<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Psr\Log\LoggerInterface;

final readonly class WeatherSnapshotService
{
    public function __construct(
        private DashboardFeedService $feeds,
        private KeyValueRepository $keyValues,
        private LoggerInterface $logger,
        private string $openWeatherUnits,
    ) {
    }

    public function update(): void
    {
        $weather = $this->feeds->weather();
        if ($weather === null) {
            return;
        }
        $temperature = $weather['current']['temp'] ?? null;
        $timestamp = $weather['current']['dt'] ?? null;
        if ((!is_int($temperature) && !is_float($temperature)) || !is_finite((float) $temperature)
            || !is_int($timestamp) || $timestamp <= 0) {
            $this->logger->warning('Weather observation is missing a valid temperature or timestamp.');
            return;
        }
        $celsius = match (strtolower(trim($this->openWeatherUnits))) {
            'metric', 'metrics' => (float) $temperature,
            'imperial' => ($temperature - 32) * 5 / 9,
            'standard' => $temperature - 273.15,
            default => throw new \LogicException('Invalid weather units.'),
        };
        $this->keyValues->setValue(KeyValueKey::Weather, [
            'temperatureCelsius' => $celsius,
            'observedAt' => (new \DateTimeImmutable('@'.$timestamp))->format(DATE_ATOM),
        ]);
    }
}
