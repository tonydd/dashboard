<?php

namespace App\Tests\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\LocalTransportService;
use App\Service\NotificationSources;
use App\Service\WasteCollectionService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;

final class NotificationSourcesTest extends TestCase
{
    public function testMeasurementsAndFreshness(): void
    {
        $now = new \DateTimeImmutable('2026-07-10 12:00:00 UTC');
        $values = [
            'Weather' => ['temperatureCelsius' => -2, 'observedAt' => '2026-07-10T11:55:00+00:00'],
            'Heating' => ['rooms' => [['entityId' => 'climate.salon', 'name' => 'Salon', 'temperature' => 19.5]]],
            'Thermor' => ['waterTemperature' => 49.0],
            'Solar' => ['production' => 1300.0],
            'WaterQuality' => ['score' => 7.5, 'sampleCount' => 3, 'oldestSampleAt' => '2026-07-01'],
            'Fuel' => ['Gazole' => ['price' => 1.8]],
            'WasteCollections' => ['household' => ['2026-07-12'], 'recycling' => []],
        ];
        $times = array_fill_keys(array_keys($values), $now);
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->willReturnCallback(static function (KeyValueKey $key) use (&$values) {
            return $values[$key->name] ?? null;
        });
        $repository->method('getUpdatedAt')->willReturnCallback(static function (KeyValueKey $key) use (&$times) {
            return $times[$key->name] ?? null;
        });
        $repository->method('getSnapshot')->willReturnCallback(static function (KeyValueKey $key) use (&$values, &$times) {
            return ['value' => $values[$key->name] ?? null, 'updatedAt' => $times[$key->name] ?? null];
        });
        $sources = new NotificationSources($repository, new LocalTransportService(new MockHttpClient(), $repository), new WasteCollectionService($repository, new NullLogger()));
        foreach ([
            ['outdoor', null, -2],
            ['room', 'climate.salon', 19.5],
            ['water_heater', null, 49.0],
            ['solar', null, 1300.0],
            ['water_quality', null, 7.5],
            ['fuel', 'Gazole', 1.8],
            ['waste', 'household', 2],
        ] as [$source, $parameter, $value]) {
            self::assertSame($value, $sources->read($source, $parameter, $now)['value'], $source);
        }
        self::assertSame('Salon', $sources->definitions()['room']['parameters']['climate.salon']);
        self::assertSame('unavailable', $sources->read('room', 'climate.missing', $now)['reason']);
        self::assertSame('unavailable', $sources->read('waste', 'recycling', $now)['reason']);
        $values['Solar']['available'] = false;
        self::assertNull($sources->read('solar', null, $now)['value']);
        $values['WaterQuality']['sampleCount'] = 0;
        self::assertNull($sources->read('water_quality', null, $now)['value']);
        $values['WaterQuality']['sampleCount'] = 3;
        $values['WaterQuality']['oldestSampleAt'] = '2024-01-01';
        self::assertSame('stale', $sources->read('water_quality', null, $now)['reason']);
        $values['Weather']['observedAt'] = '2026-07-10T11:29:59+00:00';
        self::assertSame('stale', $sources->read('outdoor', null, $now)['reason']);
        foreach (['Heating', 'Thermor', 'Solar', 'WaterQuality', 'Fuel'] as $key) {
            $times[$key] = $now->modify('-2 days');
        }
        foreach (['room', 'water_heater', 'solar', 'water_quality', 'fuel'] as $source) {
            self::assertSame('stale', $sources->read($source, null, $now)['reason']);
        }
    }

    public function testTrainRequiresFreshRealtimeAndHasStableJourneyIdentity(): void
    {
        $now = new \DateTimeImmutable('2026-07-10 12:00:00 UTC');
        $data = [
            'jour' => '2026-07-10', 'collecte_le' => '2026-07-10T13:59:00+02:00',
            'perime_apres' => '2026-07-10T14:10:00+02:00', 'noms' => ['x' => 'Ville'],
            'passages' => [['n' => '123', 'd' => 51000, 'de' => 'x', 'rd' => 600, 'an' => true]],
        ];
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->willReturnCallback(static function (KeyValueKey $key) use (&$data) {
            return $key === KeyValueKey::TrainDepartures ? $data : null;
        });
        $sources = new NotificationSources($repository, new LocalTransportService(new MockHttpClient(), $repository), new WasteCollectionService($repository, new NullLogger()));
        $delay = $sources->read('train_delay', null, $now);
        self::assertSame(10, $delay['value']);
        self::assertTrue($sources->read('train_cancelled', null, $now)['value']);
        $data['passages'][0]['rd'] = 1200;
        self::assertSame($delay['subject'], $sources->read('train_delay', null, $now)['subject']);
        $data['passages'][0]['nm'] = true;
        self::assertNull($sources->read('train_cancelled', null, $now)['value']);
        unset($data['passages'][0]['nm']);
        $data['perime_apres'] = '2026-07-10T13:59:00+02:00';
        self::assertNull($sources->read('train_delay', null, $now)['value']);
    }

    public function testFreshnessBoundariesForCollectedSources(): void
    {
        $now = new \DateTimeImmutable('2026-07-10 12:00:00 UTC');
        foreach ([
            ['room', KeyValueKey::Heating, ['rooms' => [['entityId' => 'climate.a', 'temperature' => 20]]], 'climate.a', 300],
            ['solar', KeyValueKey::Solar, ['production' => 20], null, 300],
            ['water_heater', KeyValueKey::Thermor, ['waterTemperature' => 20], null, 900],
            ['fuel', KeyValueKey::Fuel, ['Gazole' => ['price' => 2]], 'Gazole', 10800],
            ['water_quality', KeyValueKey::WaterQuality, ['score' => 8, 'sampleCount' => 1, 'oldestSampleAt' => '2026-07-01'], null, 129600],
        ] as [$source, $key, $data, $parameter, $maxAge]) {
            $timestamp = $now->modify("-$maxAge seconds");
            $repository = $this->createMock(KeyValueRepository::class);
            $repository->method('getSnapshot')->willReturnCallback(static function (KeyValueKey $requested) use ($key, $data, &$timestamp) {
                return ['value' => $requested === $key ? $data : null, 'updatedAt' => $timestamp];
            });
            $sources = new NotificationSources($repository, new LocalTransportService(new MockHttpClient(), $repository), new WasteCollectionService($repository, new NullLogger()));
            self::assertNotNull($sources->read($source, $parameter, $now)['value'], $source);
            $timestamp = $timestamp->modify('-1 second');
            self::assertSame('stale', $sources->read($source, $parameter, $now)['reason'], $source);
            $timestamp = $now->modify('+1 second');
            self::assertSame('stale', $sources->read($source, $parameter, $now)['reason'], $source);
        }
    }

    public function testCameraMotionFreshDetectionReturnsTrueWithUniqueSubject(): void
    {
        $now = new \DateTimeImmutable('2026-07-10 12:00:00 UTC');
        $detectedAt = $now->modify('-30 seconds')->format(\DateTimeInterface::ATOM);
        $data = ['garage' => ['detectedAt' => $detectedAt, 'confidence' => 0.85]];
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getSnapshot')->willReturnCallback(static function (\App\Enum\KeyValueKey $key) use ($data, $now) {
            return ['value' => $key === \App\Enum\KeyValueKey::CameraMotion ? $data : null, 'updatedAt' => $now];
        });
        $sources = new NotificationSources($repository, new LocalTransportService(new MockHttpClient(), $repository), new WasteCollectionService($repository, new NullLogger()));

        $result = $sources->read('camera_motion', 'garage', $now);
        self::assertTrue($result['value']);
        self::assertNull($result['reason']);
        self::assertSame(24, strlen($result['subject']));
        self::assertStringStartsWith(substr(hash('sha256', 'garage|'.$detectedAt), 0, 24), $result['subject']);
    }

    public function testCameraMotionStaleReturnsUnavailable(): void
    {
        $now = new \DateTimeImmutable('2026-07-10 12:00:00 UTC');
        $detectedAt = $now->modify('-180 seconds')->format(\DateTimeInterface::ATOM);
        $data = ['garage' => ['detectedAt' => $detectedAt, 'confidence' => 0.85]];
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getSnapshot')->willReturnCallback(static function (\App\Enum\KeyValueKey $key) use ($data, $now) {
            return ['value' => $key === \App\Enum\KeyValueKey::CameraMotion ? $data : null, 'updatedAt' => $now];
        });
        $sources = new NotificationSources($repository, new LocalTransportService(new MockHttpClient(), $repository), new WasteCollectionService($repository, new NullLogger()));

        $result = $sources->read('camera_motion', 'garage', $now);
        self::assertNull($result['value']);
        self::assertSame('stale', $result['reason']);
    }

    public function testCameraMotionUnknownCameraReturnsInvalidParameter(): void
    {
        $now = new \DateTimeImmutable('2026-07-10 12:00:00 UTC');
        $data = ['garage' => ['detectedAt' => $now->format(\DateTimeInterface::ATOM), 'confidence' => 0.85]];
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getSnapshot')->willReturnCallback(static function (\App\Enum\KeyValueKey $key) use ($data, $now) {
            return ['value' => $key === \App\Enum\KeyValueKey::CameraMotion ? $data : null, 'updatedAt' => $now];
        });
        $sources = new NotificationSources($repository, new LocalTransportService(new MockHttpClient(), $repository), new WasteCollectionService($repository, new NullLogger()));

        $result = $sources->read('camera_motion', 'unknown_camera', $now);
        self::assertNull($result['value']);
        self::assertSame('invalid_parameter', $result['reason']);
    }

    public function testCameraMotionDifferentEventsHaveDifferentSubjects(): void
    {
        $now = new \DateTimeImmutable('2026-07-10 12:00:00 UTC');
        $detectedAt1 = $now->modify('-30 seconds')->format(\DateTimeInterface::ATOM);
        $detectedAt2 = $now->modify('-10 seconds')->format(\DateTimeInterface::ATOM);

        $sources = new NotificationSources(
            $this->mockRepoForCameraMotion(['garage' => ['detectedAt' => $detectedAt1, 'confidence' => 0.5]], $now),
            new LocalTransportService(new MockHttpClient(), $this->createMock(KeyValueRepository::class)),
            new WasteCollectionService($this->createMock(KeyValueRepository::class), new NullLogger())
        );
        $result1 = $sources->read('camera_motion', 'garage', $now);

        $repository2 = $this->mockRepoForCameraMotion(['garage' => ['detectedAt' => $detectedAt2, 'confidence' => 0.7]], $now);
        $sources2 = new NotificationSources($repository2, new LocalTransportService(new MockHttpClient(), $repository2), new WasteCollectionService($repository2, new NullLogger()));
        $result2 = $sources2->read('camera_motion', 'garage', $now);

        self::assertNotSame($result1['subject'], $result2['subject']);
    }

    private function mockRepoForCameraMotion(array $data, \DateTimeImmutable $now): KeyValueRepository
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getSnapshot')->willReturnCallback(static function (\App\Enum\KeyValueKey $key) use ($data, $now) {
            return ['value' => $key === \App\Enum\KeyValueKey::CameraMotion ? $data : null, 'updatedAt' => $now];
        });
        return $repository;
    }
}
