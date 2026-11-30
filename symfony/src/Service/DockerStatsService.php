<?php

namespace App\Service;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

class DockerStatsService
{
    private const CACHE_KEY = 'docker_stats_snapshot';
    private const CACHE_TTL_SECONDS = 10;
    private const REQUEST_TIMEOUT_SECONDS = 4;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly string $socketPath = '/var/run/docker.sock',
    ) {
    }

    /**
     * @return array{
     *     available: bool,
     *     reason: ?string,
     *     totalSwapBytes: ?int,
     *     containers: list<array{
     *         id: string,
     *         name: string,
     *         image: string,
     *         state: string,
     *         status: string,
     *         cpuPercent: ?float,
     *         memoryUsedBytes: ?int,
     *         memoryLimitBytes: ?int,
     *         memoryPercent: ?float,
     *         swapBytes: ?int,
     *     }>,
     * }
     */
    public function getStats(bool $forceRefresh = false): array
    {
        if ($forceRefresh) {
            return $this->fetchStats();
        }

        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::CACHE_TTL_SECONDS);

            return $this->fetchStats();
        });
    }

    public function totalSwapBytes(): ?int
    {
        $stats = $this->getStats();
        if (!$stats['available']) {
            return null;
        }

        return $stats['totalSwapBytes'];
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array{
     *     cpuPercent: ?float,
     *     memoryUsedBytes: ?int,
     *     memoryLimitBytes: ?int,
     *     memoryPercent: ?float,
     *     swapBytes: ?int,
     * }
     */
    public static function parseContainerStats(array $raw): array
    {
        return [
            'cpuPercent' => self::computeCpuPercent($raw),
            ...self::computeMemoryAndSwap($raw),
        ];
    }

    private function fetchStats(): array
    {
        if (!file_exists($this->socketPath)) {
            return $this->unavailable('Socket Docker absent (/var/run/docker.sock non monté)');
        }
        if (!is_readable($this->socketPath)) {
            return $this->unavailable('Socket Docker non lisible par le processus PHP');
        }

        $containersRaw = $this->requestJson('/containers/json?all=1');
        if (!is_array($containersRaw)) {
            return $this->unavailable('Impossible d’interroger l’API Docker');
        }

        $runningIds = [];
        foreach ($containersRaw as $container) {
            if (is_array($container) && ($container['State'] ?? '') === 'running' && is_string($container['Id'] ?? null)) {
                $runningIds[] = $container['Id'];
            }
        }

        $statsById = $this->fetchContainerStatsInParallel($runningIds);

        $containers = [];
        $totalSwapBytes = 0;
        $hasAnySwapMetric = false;

        foreach ($containersRaw as $container) {
            if (!is_array($container) || !is_string($container['Id'] ?? null)) {
                continue;
            }
            $id = $container['Id'];
            $names = is_array($container['Names'] ?? null) ? $container['Names'] : [];
            $name = isset($names[0]) && is_string($names[0]) ? ltrim($names[0], '/') : substr($id, 0, 12);
            $parsed = isset($statsById[$id])
                ? self::parseContainerStats($statsById[$id])
                : [
                    'cpuPercent' => null,
                    'memoryUsedBytes' => null,
                    'memoryLimitBytes' => null,
                    'memoryPercent' => null,
                    'swapBytes' => null,
                ];

            if ($parsed['swapBytes'] !== null) {
                $totalSwapBytes += $parsed['swapBytes'];
                $hasAnySwapMetric = true;
            }

            $containers[] = [
                'id' => substr($id, 0, 12),
                'name' => $name,
                'image' => is_string($container['Image'] ?? null) ? $container['Image'] : '',
                'state' => is_string($container['State'] ?? null) ? $container['State'] : 'unknown',
                'status' => is_string($container['Status'] ?? null) ? $container['Status'] : '',
                ...$parsed,
            ];
        }

        usort($containers, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return [
            'available' => true,
            'reason' => null,
            'totalSwapBytes' => $hasAnySwapMetric ? $totalSwapBytes : null,
            'containers' => $containers,
        ];
    }

    private function unavailable(string $reason): array
    {
        return [
            'available' => false,
            'reason' => $reason,
            'totalSwapBytes' => null,
            'containers' => [],
        ];
    }

    private function requestJson(string $path): mixed
    {
        $ch = $this->createCurlHandle($path);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($body) || $status < 200 || $status >= 300) {
            return null;
        }

        try {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * @param list<string> $containerIds
     *
     * @return array<string, array<string, mixed>>
     */
    private function fetchContainerStatsInParallel(array $containerIds): array
    {
        if ($containerIds === []) {
            return [];
        }

        $multi = curl_multi_init();
        $handles = [];
        foreach ($containerIds as $id) {
            $ch = $this->createCurlHandle(sprintf('/containers/%s/stats?stream=false', rawurlencode($id)));
            curl_multi_add_handle($multi, $ch);
            $handles[$id] = $ch;
        }

        do {
            $status = curl_multi_exec($multi, $active);
            if ($active) {
                curl_multi_select($multi, 0.5);
            }
        } while ($active && $status === CURLM_OK);

        $results = [];
        foreach ($handles as $id => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if (is_string($body) && $code >= 200 && $code < 300) {
                try {
                    $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        $results[$id] = $decoded;
                    }
                } catch (\JsonException) {
                }
            }
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);

        return $results;
    }

    private function createCurlHandle(string $path): \CurlHandle
    {
        $ch = curl_init('http://localhost' . $path);
        curl_setopt_array($ch, [
            CURLOPT_UNIX_SOCKET_PATH => $this->socketPath,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);

        return $ch;
    }

    private static function computeCpuPercent(array $raw): ?float
    {
        $cpuStats = $raw['cpu_stats'] ?? null;
        $preCpuStats = $raw['precpu_stats'] ?? null;
        if (!is_array($cpuStats) || !is_array($preCpuStats)) {
            return null;
        }

        $totalUsage = $cpuStats['cpu_usage']['total_usage'] ?? null;
        $preTotalUsage = $preCpuStats['cpu_usage']['total_usage'] ?? null;
        $systemUsage = $cpuStats['system_cpu_usage'] ?? null;
        $preSystemUsage = $preCpuStats['system_cpu_usage'] ?? null;

        if (!is_numeric($totalUsage) || !is_numeric($preTotalUsage) || !is_numeric($systemUsage) || !is_numeric($preSystemUsage)) {
            return null;
        }

        $cpuDelta = (float) $totalUsage - (float) $preTotalUsage;
        $systemDelta = (float) $systemUsage - (float) $preSystemUsage;
        if ($systemDelta <= 0.0 || $cpuDelta < 0.0) {
            return 0.0;
        }

        $onlineCpus = $cpuStats['online_cpus'] ?? null;
        if (!is_numeric($onlineCpus) || (int) $onlineCpus <= 0) {
            $perCpu = $cpuStats['cpu_usage']['percpu_usage'] ?? [];
            $onlineCpus = is_array($perCpu) && count($perCpu) > 0 ? count($perCpu) : 1;
        }

        return round(($cpuDelta / $systemDelta) * (int) $onlineCpus * 100.0, 2);
    }

    /**
     * @return array{
     *     memoryUsedBytes: ?int,
     *     memoryLimitBytes: ?int,
     *     memoryPercent: ?float,
     *     swapBytes: ?int,
     * }
     */
    private static function computeMemoryAndSwap(array $raw): array
    {
        $memStats = $raw['memory_stats'] ?? null;
        if (!is_array($memStats)) {
            return [
                'memoryUsedBytes' => null,
                'memoryLimitBytes' => null,
                'memoryPercent' => null,
                'swapBytes' => null,
            ];
        }

        $stats = is_array($memStats['stats'] ?? null) ? $memStats['stats'] : [];
        $usage = is_numeric($memStats['usage'] ?? null) ? (int) $memStats['usage'] : null;
        $limit = is_numeric($memStats['limit'] ?? null) ? (int) $memStats['limit'] : null;

        $cache = 0;
        if (is_numeric($stats['inactive_file'] ?? null)) {
            $cache = (int) $stats['inactive_file'];
        } elseif (is_numeric($stats['cache'] ?? null)) {
            $cache = (int) $stats['cache'];
        }

        $usedBytes = $usage !== null ? max(0, $usage - $cache) : null;
        $memoryPercent = ($usedBytes !== null && $limit !== null && $limit > 0)
            ? round(($usedBytes / $limit) * 100.0, 1)
            : null;

        $swapBytes = null;
        if (is_numeric($stats['swap'] ?? null)) {
            $swapBytes = max(0, (int) $stats['swap']);
        } elseif (is_numeric($stats['total_swap'] ?? null)) {
            $swapBytes = max(0, (int) $stats['total_swap']);
        }

        return [
            'memoryUsedBytes' => $usedBytes,
            'memoryLimitBytes' => $limit,
            'memoryPercent' => $memoryPercent,
            'swapBytes' => $swapBytes,
        ];
    }
}
