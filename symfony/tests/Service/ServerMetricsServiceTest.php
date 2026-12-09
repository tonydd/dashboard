<?php

namespace App\Tests\Service;

use App\Entity\ServerStat;
use App\Repository\ServerStatRepository;
use App\Service\CameraEventRetention;
use App\Service\DockerStatsService;
use App\Service\ServerMetricsService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class ServerMetricsServiceTest extends TestCase
{
    public function testCollectSnapshotReturnsSafeValuesWhenHostMetricsAreUnavailable(): void
    {
        $service = new ServerMetricsService(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(ServerStatRepository::class),
            $this->createMock(DockerStatsService::class),
            $this->createMock(CameraEventRetention::class),
            procPath: '/path/that/does/not/exist',
            sysThermalPath: '/path/that/does/not/exist',
            diskPath: '/path/that/does/not/exist',
        );

        $snapshot = $service->collectSnapshot();

        self::assertArrayHasKey('hostname', $snapshot);
        self::assertArrayHasKey('loadAvg', $snapshot);
        self::assertArrayHasKey('cores', $snapshot);
        self::assertNull($snapshot['memory']);
        self::assertNull($snapshot['swap']);
        self::assertNull($snapshot['uptimeSeconds']);
        self::assertNull($snapshot['network']);
        self::assertSame(['usedBytes' => null, 'hitRate' => null], $snapshot['opcache']);
    }

    public function testCollectSnapshotReadsNetworkCountersAndPhpProcesses(): void
    {
        $procPath = sys_get_temp_dir() . '/dashboard-proc-' . bin2hex(random_bytes(6));
        mkdir($procPath);
        mkdir($procPath . '/101');
        mkdir($procPath . '/202');
        mkdir($procPath . '/net');
        file_put_contents($procPath . '/101/comm', "php\n");
        file_put_contents($procPath . '/202/comm', "php-fpm\n");
        file_put_contents(
            $procPath . '/net/dev',
            "Inter-| Receive | Transmit\n"
                . " face |bytes packets errs drop fifo frame compressed multicast|bytes packets errs drop fifo colls carrier compressed\n"
                . " eth0: 100 0 0 0 0 0 0 0 900 0 0 0 0 0 0 0\n"
                . "   lo: 50 0 0 0 0 0 0 0 50 0 0 0 0 0 0 0\n",
        );

        try {
            $service = new ServerMetricsService(
                $this->createMock(EntityManagerInterface::class),
                $this->createMock(ServerStatRepository::class),
                $this->createMock(DockerStatsService::class),
                $this->createMock(CameraEventRetention::class),
                procPath: $procPath,
                sysThermalPath: '/path/that/does/not/exist',
                diskPath: '/path/that/does/not/exist',
            );

            $snapshot = $service->collectSnapshot();

            self::assertSame(['rxBytes' => 100, 'txBytes' => 900], $snapshot['network']);
            self::assertSame(2, $snapshot['phpProcessCount']);
        } finally {
            unlink($procPath . '/101/comm');
            unlink($procPath . '/202/comm');
            unlink($procPath . '/net/dev');
            rmdir($procPath . '/101');
            rmdir($procPath . '/202');
            rmdir($procPath . '/net');
            rmdir($procPath);
        }
    }

    public function testHistoryClampsRequestedDaysAndSummarizesAvailableTemperatures(): void
    {
        $now = new \DateTimeImmutable('2026-11-30T12:00:00+00:00');
        $rows = [
            (new ServerStat($now->sub(new \DateInterval('P1D'))))
                ->setCpuTempCelsius(40.0)
                ->setCpuLoad1m(0.5),
            (new ServerStat($now))
                ->setCpuTempCelsius(50.0)
                ->setCpuLoad1m(1.25),
        ];
        $repository = $this->createMock(ServerStatRepository::class);
        $repository->expects(self::once())
            ->method('findSince')
            ->with($now->sub(new \DateInterval('P7D')))
            ->willReturn($rows);

        $service = new ServerMetricsService(
            $this->createMock(EntityManagerInterface::class),
            $repository,
            $this->createMock(DockerStatsService::class),
            $this->createMock(CameraEventRetention::class),
            sysThermalPath: '/path/that/does/not/exist',
        );

        $history = $service->history(30, $now);

        self::assertSame(7, $history['days']);
        self::assertSame(7, $history['retentionDays']);
        self::assertSame([
            'minTemp' => 40.0,
            'maxTemp' => 50.0,
            'avgTemp' => 45.0,
            'currentTemp' => 50.0,
        ], $history['summary']);
        self::assertCount(2, $history['points']);
        self::assertSame(1.25, $history['points'][1]['cpuLoad1m']);
    }

    public function testEmptyHistoryUsesOneDayMinimumAndReturnsNullCurrentTemperature(): void
    {
        $repository = $this->createMock(ServerStatRepository::class);
        $repository->expects(self::once())->method('findSince')->willReturn([]);

        $service = new ServerMetricsService(
            $this->createMock(EntityManagerInterface::class),
            $repository,
            $this->createMock(DockerStatsService::class),
            $this->createMock(CameraEventRetention::class),
            sysThermalPath: '/path/that/does/not/exist',
        );

        $history = $service->history(0, new \DateTimeImmutable('2026-11-30T12:00:00+00:00'));

        self::assertSame(1, $history['days']);
        self::assertSame([
            'minTemp' => null,
            'maxTemp' => null,
            'avgTemp' => null,
            'currentTemp' => null,
        ], $history['summary']);
        self::assertSame([], $history['points']);
    }
}
