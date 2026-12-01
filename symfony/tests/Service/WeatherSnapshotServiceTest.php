<?php

namespace App\Tests\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Scheduler\Handler\WeatherSnapshotHandler;
use App\Scheduler\Message\WeatherSnapshotMessage;
use App\Service\DashboardFeedService;
use App\Service\WeatherSnapshotService;
use PHPUnit\Framework\TestCase;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WeatherSnapshotServiceTest extends TestCase
{
    public function testConvertsAndPreservesProviderObservationTime(): void
    {
        $client = new MockHttpClient(new MockResponse('{"current":{"temp":32,"dt":1767225600}}'));
        $logger = new NullLogger();
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())->method('setValue')->with(KeyValueKey::Weather, [
            'temperatureCelsius' => 0.0, 'observedAt' => '2026-01-01T00:00:00+00:00',
        ]);
        $feeds = new DashboardFeedService($client, $logger, 'https://weather.test', 'key', '48', '7', 'imperial', 'fr');
        (new WeatherSnapshotService($feeds, $repository, $logger, 'imperial'))->update();
    }

    public function testInvalidObservationDoesNotOverwriteSnapshot(): void
    {
        $client = new MockHttpClient(new MockResponse('{"current":{"temp":10}}'));
        $logger = new NullLogger();
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::never())->method('setValue');
        $feeds = new DashboardFeedService($client, $logger, 'https://weather.test', 'key', '48', '7', 'metric', 'fr');
        (new WeatherSnapshotService($feeds, $repository, $logger, 'metric'))->update();
    }

    public function testInactiveRulesDoNotPollWeather(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            self::fail('Weather must not be requested without an active rule.');
        });
        $logger = new NullLogger();
        $repository = $this->createMock(KeyValueRepository::class);
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $feeds = new DashboardFeedService($client, $logger, 'https://weather.test', 'key', '48', '7', 'metric', 'fr');
        (new WeatherSnapshotHandler($connection, new WeatherSnapshotService($feeds, $repository, $logger, 'metric')))(new WeatherSnapshotMessage());
        self::assertTrue(true);
    }
}
