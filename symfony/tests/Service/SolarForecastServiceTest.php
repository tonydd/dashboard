<?php

namespace App\Tests\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Repository\SolarStatRepository;
use App\Service\SolarForecastService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SolarForecastServiceTest extends TestCase
{
    /** KeyValue mocké avec capture des écritures setValue(). */
    private function keyValues(array &$written): KeyValueRepository
    {
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn(null);
        $keyValues->method('setValue')->willReturnCallback(
            static function (KeyValueKey $key, mixed $value) use (&$written): void {
                $written[] = [$key, $value];
            },
        );

        return $keyValues;
    }

    private function service(MockHttpClient $http, KeyValueRepository $keyValues, float $maxProduction = 4200.0): SolarForecastService
    {
        $solarStats = $this->createMock(SolarStatRepository::class);
        $solarStats->method('findMaxProduction')->willReturn($maxProduction);

        return new SolarForecastService(
            $http,
            $keyValues,
            $solarStats,
            new NullLogger(),
            '48.937446',
            '7.884270',
            35.0,
            0,
            '',
        );
    }

    public function testStoresDailyForecastWithEstimatedKwp(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = $url;

            return new MockResponse(json_encode([
                'message' => 'Success',
                'type' => 'Success',
                'result' => [
                    'watts' => [0, 400, 2400, 3600],
                    'watt_hours_period' => [0, 300, 1900, 3000],
                    'watt_hours_day' => ['2026-11-27' => 12.4, '2026-11-28' => 9.8],
                    'period' => ['start' => '2026-11-27T07:00:00+01:00', 'end' => '2026-11-28T18:00:00+01:00'],
                ],
            ]));
        });
        $written = [];

        $this->service($http, $this->keyValues($written))->update();

        // kWp estimé depuis la production max Tuya : ceil(4.2 / 0.25) * 0.25 = 4.25.
        $this->assertSame('https://api.forecast.solar/estimate/48.937446/7.884270/35.000000/0/4.250000', $requests[0]);

        $this->assertCount(1, $written);
        [$key, $value] = $written[0];
        $this->assertSame(KeyValueKey::SolarForecast, $key);
        $this->assertTrue($value['available']);
        $this->assertSame(['2026-11-27' => 12.4, '2026-11-28' => 9.8], $value['daily']);
        // Pic : 3600 W à l'index 3 du tableau horaire (10:00 heure de Paris).
        $this->assertSame(3600.0, $value['peakWatts']);
        $this->assertSame('10h00', $value['peakHour']);
        $this->assertSame(4.25, $value['params']['kwp']);
        $this->assertTrue($value['params']['kwpEstimated']);
    }

    public function testAcceptsWattHoursDayListForm(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            return new MockResponse(json_encode([
                'result' => [
                    'watts' => [],
                    'watt_hours_day' => [11.0, 8.2],
                    'period' => ['start' => '2026-11-27T07:00:00+01:00'],
                ],
            ]));
        });
        $written = [];

        $this->service($http, $this->keyValues($written))->update();

        [$key, $value] = $written[0];
        $this->assertSame(['2026-11-27' => 11.0, '2026-11-28' => 8.2], $value['daily']);
        $this->assertNull($value['peakWatts']);
    }

    public function testConfiguredKwpOverridesEstimation(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = $url;

            return new MockResponse(json_encode(['result' => ['watt_hours_day' => ['2026-11-27' => 5.0], 'watts' => [], 'period' => []]]));
        });
        $written = [];
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('setValue')->willReturnCallback(
            static function (KeyValueKey $key, mixed $value) use (&$written): void {
                $written[] = [$key, $value];
            },
        );

        $solarStats = $this->createMock(SolarStatRepository::class);
        $service = new SolarForecastService($http, $keyValues, $solarStats, new NullLogger(), '48.937446', '7.884270', 30.0, 90, '3.5');
        $service->update();

        $this->assertSame('https://api.forecast.solar/estimate/48.937446/7.884270/30.000000/90/3.500000', $requests[0]);
        $this->assertSame(3.5, $written[0][1]['params']['kwp']);
        $this->assertFalse($written[0][1]['params']['kwpEstimated']);
    }

    public function testFallsBackToHomeCoordinatesWhenWeatherCoordinatesAreUnset(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = $url;

            return new MockResponse(json_encode(['result' => ['watt_hours_day' => ['2026-11-27' => 5.0], 'watts' => [], 'period' => []]]));
        });
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('setValue')->willReturnCallback(static function (): void {});
        $solarStats = $this->createMock(SolarStatRepository::class);

        $service = new SolarForecastService($http, $keyValues, $solarStats, new NullLogger(), 'TO_BE_DEFINED', 'TO_BE_DEFINED', 35.0, 0, '');
        $service->update();

        $this->assertSame('https://api.forecast.solar/estimate/48.937446/7.884270/35.000000/0/0.500000', $requests[0]);
    }

    public function testParsesTheRealApiWattsDictionaryForm(): void
    {
        // Forme réelle de forecast.solar (v2) : watts/watt_hours_day indexés
        // par horodatage/date, sans champ « period ».
        $http = new MockHttpClient(static function (): MockResponse {
            return new MockResponse(json_encode([
                'result' => [
                    'watts' => ['2026-12-07 09:00:00' => 117, '2026-12-07 12:00:00' => 238, '2026-12-07 15:00:00' => 128],
                    'watt_hours_day' => ['2026-12-07' => 1371],
                ],
            ]));
        });
        $written = [];

        $this->service($http, $this->keyValues($written))->update();

        [$key, $value] = $written[0];
        $this->assertTrue($value['available']);
        $this->assertSame(['2026-12-07' => 1371.0], $value['daily']);
        $this->assertSame(238.0, $value['peakWatts']);
        $this->assertSame('12h00', $value['peakHour']);
    }

    public function testMarksUnavailableOnTransportError(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            throw new \Symfony\Component\HttpClient\Exception\TransportException('DNS failure');
        });
        $written = [];

        $this->service($http, $this->keyValues($written))->update();

        [$key, $value] = $written[0];
        $this->assertSame(KeyValueKey::SolarForecast, $key);
        $this->assertFalse($value['available']);
    }

    public function testMarksUnavailableOnInvalidPayload(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            return new MockResponse(json_encode(['result' => ['watts' => []]]));
        });
        $written = [];

        $this->service($http, $this->keyValues($written))->update();

        $this->assertFalse($written[0][1]['available']);
    }
}
