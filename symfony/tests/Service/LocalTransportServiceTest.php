<?php

namespace App\Tests\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\LocalTransportService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class LocalTransportServiceTest extends TestCase
{
    public function testUpdateStoresOnlyValidStationData(): void
    {
        $data = $this->feed();
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())->method('setValue')->with(KeyValueKey::TrainDepartures, $data);
        $client = new MockHttpClient(static function (string $method, string $url) use ($data): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://api.trainnomade.fr/gare/87213421.json', $url);

            return new MockResponse(json_encode($data, JSON_THROW_ON_ERROR));
        });

        (new LocalTransportService($client, $repository))->update();
    }

    public function testInvalidUpstreamResponseDoesNotOverwriteLastFeed(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::never())->method('setValue');
        $service = new LocalTransportService(new MockHttpClient(new MockResponse('{"passages":[]}')), $repository);
        $this->expectException(\UnexpectedValueException::class);
        $service->update();
    }

    public function testFiltersDepartedTrainsAndReportsExpiryAndCancellations(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->with(KeyValueKey::TrainDepartures)->willReturn($this->feed());
        $service = new LocalTransportService(new MockHttpClient(), $repository);

        $data = $service->departures(new \DateTimeImmutable('2026-12-01T17:40:00+01:00'));
        self::assertFalse($data['stale']);
        self::assertSame(['2', '3'], array_column($data['departures'], 'number'));
        self::assertSame('Strasbourg', $data['departures'][0]['destination']);
        self::assertSame(300, $data['departures'][0]['delay']);
        self::assertTrue($data['departures'][1]['cancelled']);
        self::assertTrue($data['departures'][1]['noRealtime']);
        $stale = $service->departures(new \DateTimeImmutable('2026-12-01T17:53:00+01:00'));
        self::assertTrue($stale['stale']);
        self::assertSame(['3'], array_column($stale['departures'], 'number'));
    }

    public function testMalformedDepartureDoesNotOverwriteLastFeed(): void
    {
        $data = $this->feed();
        $data['passages'][1]['d'] = '64200';
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::never())->method('setValue');
        $service = new LocalTransportService(
            new MockHttpClient(new MockResponse(json_encode($data, JSON_THROW_ON_ERROR))),
            $repository,
        );
        $this->expectException(\UnexpectedValueException::class);
        $service->update();
    }

    public function testUnavailableWithoutStoredFeed(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->willReturn(null);

        self::assertSame(['available' => false], (new LocalTransportService(new MockHttpClient(), $repository))->departures());
    }

    private function feed(): array
    {
        return [
            'jour' => '2026-12-01',
            'collecte_le' => '2026-12-01T17:38:00+01:00',
            'perime_apres' => '2026-12-01T17:52:00+01:00',
            'uics' => ['87213421'],
            'noms' => ['87212027' => 'Strasbourg', '87213470' => 'Wissembourg'],
            'passages' => [
                ['n' => '1', 'd' => 63600, 'de' => '87213470', 'p' => 1],
                ['n' => '2', 'd' => 64200, 'rd' => 300, 'de' => '87212027'],
                ['n' => '3', 'd' => 66000, 'de' => '87213470', 'x' => 1, 'nm' => 1],
            ],
        ];
    }
}
