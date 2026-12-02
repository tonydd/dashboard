<?php

namespace App\Tests\Repository;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class AirQualityRepositoryTest extends TestCase
{
    public function testAirQualityValueIsStored(): void
    {
        $repository = new KeyValueRepository(new ArrayAdapter(), new ArrayAdapter());

        $airQuality = [
            'score' => 8.5,
            'status' => 'Bonne qualité',
            'aqi' => 75,
            'aqi_level' => 'moderate',
            'pm25' => 30,
            'pm10' => 45,
            'ozone' => 60,
            'updated_at' => '2026-12-02T18:00:00+00:00',
        ];

        $repository->setValue(KeyValueKey::AirQuality, $airQuality);

        self::assertSame($airQuality, $repository->getValue(KeyValueKey::AirQuality));
        self::assertNotNull($repository->getUpdatedAt(KeyValueKey::AirQuality));
    }

    public function testAirQualityValueCanBeUpdated(): void
    {
        $repository = new KeyValueRepository(new ArrayAdapter(), new ArrayAdapter());

        // Initial value
        $repository->setValue(KeyValueKey::AirQuality, [
            'score' => 7.5,
            'status' => 'Qualité moyenne',
        ]);

        // Updated value
        $repository->setValue(KeyValueKey::AirQuality, [
            'score' => 9.0,
            'status' => 'Qualité excellente',
        ]);

        self::assertSame(9.0, $repository->getValue(KeyValueKey::AirQuality)['score']);
        self::assertSame('Qualité excellente', $repository->getValue(KeyValueKey::AirQuality)['status']);
        self::assertNotNull($repository->getUpdatedAt(KeyValueKey::AirQuality));
    }

    public function testAirQualityValueCanBeCleared(): void
    {
        $repository = new KeyValueRepository(new ArrayAdapter(), new ArrayAdapter());

        $repository->setValue(KeyValueKey::AirQuality, ['score' => 8.5]);

        self::assertNotNull($repository->getValue(KeyValueKey::AirQuality));

        $repository->setValue(KeyValueKey::AirQuality, []);

        self::assertEmpty($repository->getValue(KeyValueKey::AirQuality));
    }

    public function testAirQualitySnapshotReturnsValueAndTimestamp(): void
    {
        $repository = new KeyValueRepository(new ArrayAdapter(), new ArrayAdapter());

        $repository->setValue(KeyValueKey::AirQuality, [
            'score' => 8.5,
            'status' => 'Bonne qualité',
        ]);

        $snapshot = $repository->getSnapshot(KeyValueKey::AirQuality);

        self::assertNotNull($snapshot['value']);
        self::assertNotNull($snapshot['updated_at']);
        self::assertSame(['score' => 8.5, 'status' => 'Bonne qualité'], $snapshot['value']);
    }
}
