<?php

namespace App\Tests\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\AirQualityService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AirQualityServiceTest extends TestCase
{
    public function testEmptyProviderResponseUsesTheSafeDefault(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('setValue')
            ->with(KeyValueKey::AirQuality, [
                'score' => 10.0,
                'status' => 'Qualité excellente',
                'aqi' => null,
                'aqi_level' => 'good',
                'pm25' => null,
                'pm10' => null,
                'ozone' => null,
                'updated_at' => null,
            ]);

        $service = new AirQualityService(
            new MockHttpClient(new MockResponse('{}')),
            $repository,
        );

        $service->update();
    }

    public function testRepeatedUpdatesCalculateScoreBasedOnPollutants(): void
    {
        $responses = [
            new MockResponse('{"current":{"time":"2026-12-02T18:00","pm2_5":20,"pm10":15,"ozone":40,"no2":30,"sulphur_dioxide":10,"carbon_monoxide":3,"us_aqi":55},"hourly":{"time":["2026-12-02T18:00"]}}'),
        ];

        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('setValue')
            ->with(KeyValueKey::AirQuality, self::callback(static fn (array $value): bool => $value['score'] >= 8 && $value['score'] <= 10));

        $service = new AirQualityService(new MockHttpClient($responses), $repository);
        $service->update();
    }

    public function testLowPollutantLevelsResultInGoodQuality(): void
    {
        $response = '{"current":{"time":"2026-12-02T18:00","pm2_5":15,"pm10":20,"ozone":30,"no2":20,"sulphur_dioxide":5,"carbon_monoxide":2,"us_aqi":45},"hourly":{"time":["2026-12-02T18:00"]}}';

        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('setValue')
            ->with(KeyValueKey::AirQuality, self::callback(static fn (array $value): bool => $value['score'] >= 8 && $value['score'] <= 10 && $value['status'] === 'Qualité excellente' || $value['status'] === 'Bonne qualité'));

        (new AirQualityService(new MockHttpClient(new MockResponse($response)), $repository))->update();
    }

    public function testHighPollutantLevelsResultInPoorQuality(): void
    {
        $response = '{"current":{"time":"2026-12-02T18:00","pm2_5":80,"pm10":100,"ozone":120,"no2":90,"sulphur_dioxide":50,"carbon_monoxide":12,"us_aqi":200},"hourly":{"time":["2026-12-02T18:00"]}}';

        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('setValue')
            ->with(KeyValueKey::AirQuality, self::callback(static fn (array $value): bool => $value['score'] >= 0 && $value['score'] <= 6 && ($value['status'] === 'Qualité médiocre' || $value['status'] === 'Qualité faible' || $value['status'] === 'Mauvaise qualité')));

        (new AirQualityService(new MockHttpClient(new MockResponse($response)), $repository))->update();
    }

    public function testGetReturnsNullWhenNoDataAvailable(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('getValue')
            ->willReturn(null);

        $service = new AirQualityService(new MockHttpClient(), $repository);

        self::assertNull($service->get());
    }

    public function testGetReturnsDataWhenAvailable(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('getValue')
            ->willReturn([
                'score' => 8.5,
                'status' => 'Bonne qualité',
                'aqi' => 75,
                'aqi_level' => 'moderate',
                'pm25' => 30,
                'pm10' => 45,
                'ozone' => 60,
                'updated_at' => '2026-12-02T18:00',
            ]);

        $service = new AirQualityService(new MockHttpClient(), $repository);
        $data = $service->get();

        self::assertNotNull($data);
        self::assertSame(8.5, $data['score']);
        self::assertSame('Bonne qualité', $data['status']);
        self::assertSame(75, $data['aqi']);
        self->assertSame('moderate', $data['aqi_level']);
        self->assertSame(30, $data['pm25']);
        self->assertSame(45, $data['pm10']);
        self->assertSame(60, $data['ozone']);
    }

    public function testGetSnapshotReturnsValueWithTimestamp(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('getValue')
            ->willReturn([
                'score' => 7.5,
                'status' => 'Qualité moyenne',
                'aqi' => 65,
            ]);
        $repository->expects(self::once())
            ->method('getUpdatedAt')
            ->with(KeyValueKey::AirQuality)
            ->willReturn(new \DateTimeImmutable('2026-12-02T18:00:00+00:00'));

        $repository->expects(self::once())
            ->method('getSnapshot')
            ->with(KeyValueKey::AirQuality)
            ->willReturn([
                'value' => [
                    'score' => 7.5,
                    'status' => 'Qualité moyenne',
                    'aqi' => 65,
                ],
                'updated_at' => new \DateTimeImmutable('2026-12-02T18:00:00+00:00'),
            ]);

        $service = new AirQualityService(new MockHttpClient(), $repository);
        $snapshot = $service->getSnapshot();

        self::assertNotNull($snapshot);
        self::assertNotNull($snapshot['value']);
        self::assertNotNull($snapshot['updated_at']);
    }
}
