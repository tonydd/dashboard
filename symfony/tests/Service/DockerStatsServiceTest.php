<?php

namespace App\Tests\Service;

use App\Service\DockerStatsService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class DockerStatsServiceTest extends TestCase
{
    public function testParsesCpuMemoryAndSwapMetrics(): void
    {
        $stats = DockerStatsService::parseContainerStats([
            'cpu_stats' => [
                'cpu_usage' => ['total_usage' => 150, 'percpu_usage' => [1, 2, 3, 4]],
                'system_cpu_usage' => 1000,
            ],
            'precpu_stats' => [
                'cpu_usage' => ['total_usage' => 50],
                'system_cpu_usage' => 500,
            ],
            'memory_stats' => [
                'usage' => 200,
                'limit' => 300,
                'stats' => ['inactive_file' => 50, 'swap' => 10],
            ],
        ]);

        self::assertSame([
            'cpuPercent' => 80.0,
            'memoryUsedBytes' => 150,
            'memoryLimitBytes' => 300,
            'memoryPercent' => 50.0,
            'swapBytes' => 10,
        ], $stats);
    }

    public function testMissingMetricsAreReportedAsNull(): void
    {
        self::assertSame([
            'cpuPercent' => null,
            'memoryUsedBytes' => null,
            'memoryLimitBytes' => null,
            'memoryPercent' => null,
            'swapBytes' => null,
        ], DockerStatsService::parseContainerStats([]));
    }

    public function testMissingDockerSocketReturnsAnUnavailableSnapshot(): void
    {
        $service = new DockerStatsService(new ArrayAdapter(), '/path/that/does/not/exist');

        self::assertSame([
            'available' => false,
            'reason' => 'Socket Docker absent (/var/run/docker.sock non monté)',
            'totalSwapBytes' => null,
            'containers' => [],
        ], $service->getStats());
    }
}
