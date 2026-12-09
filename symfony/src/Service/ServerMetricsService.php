<?php

namespace App\Service;

use App\Entity\ServerStat;
use App\Repository\ServerStatRepository;
use Doctrine\ORM\EntityManagerInterface;

class ServerMetricsService
{
    public const RETENTION_DAYS = 7;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ServerStatRepository $serverStats,
        private readonly DockerStatsService $dockerStats,
        private readonly CameraEventRetention $cameraRetention,
        private readonly string $procPath = '/proc',
        private readonly string $sysThermalPath = '/sys/class/thermal',
        private readonly string $diskPath = '/var/www/html',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function collectSnapshot(): array
    {
        $loadAvg = sys_getloadavg();

        return [
            'hostname' => gethostname() ?: null,
            'loadAvg' => is_array($loadAvg) ? array_map('floatval', $loadAvg) : [],
            'cores' => $this->coreCount(),
            'cpuTempCelsius' => $this->readCpuTempCelsius(),
            'memory' => $this->memoryStatus(),
            'swap' => $this->swapStatus(),
            'disk' => $this->diskStatus(),
            'uptimeSeconds' => $this->uptimeSeconds(),
            'network' => $this->networkStatus(),
            'gpuTempCelsius' => $this->readGpuTempCelsius(),
            'gpuLoadPercent' => $this->readGpuLoadPercent(),
            'phpProcessCount' => $this->getPhpProcessCount(),
            'opcache' => $this->readOpcacheStatus(),
            // Occupation du volume média caméra via la rétention (le service ne
            // connaît pas lui-même le budget, exprimé en paramètre).
            'cameraMedia' => $this->cameraRetention->mediaUsage(),
        ];
    }

    /**
     * Host metrics read from /proc and /sys; inside a container these reflect
     * the host, which is what matters on a single-board home server.
     *
     * @return array<string, mixed>
     */
    private function readGpuTempCelsius(): ?float
    {
        // Try to find a thermal zone that mentions 'gpu' in its name
        $candidates = glob($this->sysThermalPath . '/thermal_zone*/temp') ?: [];
        foreach ($candidates as $path) {
            $namePath = dirname($path) . '/type';
            if (is_file($namePath)) {
                $type = strtolower(trim(file_get_contents($namePath)));
                if (strpos($type, 'gpu') === false) continue;
            }
            $raw = @file_get_contents($path);
            if ($raw === false) continue;
            $trimmed = trim($raw);
            if (!is_numeric($trimmed)) continue;
            return round(((float) $trimmed) / 1000.0, 1);
        }
        return null;
    }

    private function readGpuLoadPercent(): ?float
    {
        // Use nvidia-smi if available; fallback to null
        $output = @shell_exec('nvidia-smi --query-gpu=utilization.gpu --format=csv,noheader,nounits 2>/dev/null');
        if ($output === null) return null;
        $value = trim($output);
        if (is_numeric($value)) {
            return (float) $value;
        }
        return null;
    }

    private function getPhpProcessCount(): ?int
    {
        $entries = @scandir($this->procPath);
        if ($entries === false) {
            return null;
        }

        $count = 0;
        foreach ($entries as $entry) {
            if (!ctype_digit($entry)) {
                continue;
            }

            $command = @file_get_contents($this->procPath . '/' . $entry . '/comm');
            if ($command !== false && str_starts_with(trim($command), 'php')) {
                $count++;
            }
        }

        return $count;
    }

    private function readOpcacheStatus(): array
    {
        $status = @opcache_get_status(false);
        if (!is_array($status)) {
            return ['usedBytes' => null, 'hitRate' => null];
        }
        $used = $status['memory_usage']['used_memory'] ?? null;
        $hits = $status['opcache_statistics']['hits'] ?? 0;
        $misses = $status['opcache_statistics']['misses'] ?? 0;
        $total = $hits + $misses;
        $hitRate = $total > 0 ? round(100.0 * $hits / $total, 1) : null;
        return ['usedBytes' => $used !== null ? (int) $used : null, 'hitRate' => $hitRate];
    }


    public function recordAndPrune(?\DateTimeImmutable $now = null): ServerStat
    {
        $now ??= new \DateTimeImmutable();
        $snapshot = $this->collectSnapshot();
        $loadAvg = is_array($snapshot['loadAvg']) ? $snapshot['loadAvg'] : [];

        $stat = (new ServerStat($now))
            ->setCpuTempCelsius($snapshot['cpuTempCelsius'])
            ->setCpuLoad1m(isset($loadAvg[0]) && is_numeric($loadAvg[0]) ? round((float) $loadAvg[0], 2) : null)
            ->setMemoryUsedPercent($snapshot['memory']['usedPercent'] ?? null)
            ->setSwapUsedPercent($snapshot['swap']['usedPercent'] ?? null)
            ->setDockerSwapBytes($this->dockerStats->totalSwapBytes())
            // New fields
            ->setNetworkRxBytes($snapshot['network']['rxBytes'] ?? null)
            ->setNetworkTxBytes($snapshot['network']['txBytes'] ?? null)
            ->setGpuTempCelsius($snapshot['gpuTempCelsius'] ?? null)
            ->setGpuLoadPercent($snapshot['gpuLoadPercent'] ?? null)
            ->setPhpProcessCount($snapshot['phpProcessCount'] ?? null)
            ->setOpcacheUsedBytes($snapshot['opcache']['usedBytes'] ?? null)
            ->setOpcacheHitRate($snapshot['opcache']['hitRate'] ?? null);


        $this->entityManager->persist($stat);
        $this->entityManager->flush();

        $cutoff = $now->sub(new \DateInterval(sprintf('P%dD', self::RETENTION_DAYS)));
        $this->serverStats->pruneOlderThan($cutoff);

        return $stat;
    }

    /**
     * @return array{
     *     days: int,
     *     retentionDays: int,
     *     summary: array{
     *         minTemp: ?float,
     *         maxTemp: ?float,
     *         avgTemp: ?float,
     *         currentTemp: ?float,
     *     },
     *     points: list<array{
     *         recordedAt: string,
     *         cpuTempCelsius: ?float,
     *         cpuLoad1m: ?float,
     *         memoryUsedPercent: ?int,
     *         swapUsedPercent: ?int,
     *         dockerSwapBytes: ?int,
     *     }>,
     * }
     */
    public function history(int $days = self::RETENTION_DAYS, ?\DateTimeImmutable $now = null): array
    {
        $days = max(1, min(self::RETENTION_DAYS, $days));
        $now ??= new \DateTimeImmutable();
        $since = $now->sub(new \DateInterval(sprintf('P%dD', $days)));

        $rows = $this->serverStats->findSince($since);
        $points = [];
        $temps = [];

        foreach ($rows as $row) {
            $temp = $row->getCpuTempCelsius();
            if ($temp !== null) {
                $temps[] = $temp;
            }
            $points[] = [
                'recordedAt' => $row->getRecordedAt()->format(\DateTimeInterface::ATOM),
                'cpuTempCelsius' => $temp,
                'cpuLoad1m' => $row->getCpuLoad1m(),
                'memoryUsedPercent' => $row->getMemoryUsedPercent(),
                'swapUsedPercent' => $row->getSwapUsedPercent(),
                'dockerSwapBytes' => $row->getDockerSwapBytes(),
            ];
        }

        return [
            'days' => $days,
            'retentionDays' => self::RETENTION_DAYS,
            'summary' => [
                'minTemp' => $temps !== [] ? min($temps) : null,
                'maxTemp' => $temps !== [] ? max($temps) : null,
                'avgTemp' => $temps !== [] ? round(array_sum($temps) / count($temps), 1) : null,
                'currentTemp' => $temps !== [] ? $temps[count($temps) - 1] : $this->readCpuTempCelsius(),
            ],
            'points' => $points,
        ];
    }

    public function readCpuTempCelsius(): ?float
    {
        $candidates = glob($this->sysThermalPath . '/thermal_zone*/temp') ?: [];
        sort($candidates);

        foreach ($candidates as $path) {
            $raw = @file_get_contents($path);
            if ($raw === false) {
                continue;
            }
            $trimmed = trim($raw);
            if (!is_numeric($trimmed)) {
                continue;
            }
            $celsius = round(((float) $trimmed) / 1000.0, 1);
            if ($celsius >= -20.0 && $celsius <= 130.0) {
                return $celsius;
            }
        }

        return null;
    }

    private function uptimeSeconds(): ?int
    {
        $uptime = @file_get_contents($this->procPath . '/uptime');
        if ($uptime === false) {
            return null;
        }
        $seconds = (float) strtok($uptime, ' ');

        return $seconds > 0 ? (int) $seconds : null;
    }

    private function coreCount(): ?int
    {
        $cpuinfo = @file_get_contents($this->procPath . '/cpuinfo');
        if ($cpuinfo === false) {
            return null;
        }

        return substr_count($cpuinfo, 'processor') ?: null;
    }

    /**
     * @return array{totalBytes: int, availableBytes: int, usedPercent: int}|null
     */
    private function memoryStatus(): ?array
    {
        $info = $this->parseMemInfo();
        if ($info === null || !isset($info['MemTotal'], $info['MemAvailable']) || $info['MemTotal'] === 0) {
            return null;
        }

        return [
            'totalBytes' => $info['MemTotal'],
            'availableBytes' => $info['MemAvailable'],
            'usedPercent' => (int) round(100 * (1 - $info['MemAvailable'] / $info['MemTotal'])),
        ];
    }

    /**
     * @return array{totalBytes: int, freeBytes: int, usedPercent: int}|null
     */
    private function swapStatus(): ?array
    {
        $info = $this->parseMemInfo();
        if ($info === null || !isset($info['SwapTotal']) || $info['SwapTotal'] === 0) {
            return null;
        }

        return [
            'totalBytes' => $info['SwapTotal'],
            'freeBytes' => $info['SwapFree'] ?? 0,
            'usedPercent' => (int) round(100 * (1 - ($info['SwapFree'] ?? 0) / $info['SwapTotal'])),
        ];
    }

    /**
     * @return array<string, int>|null key/values in bytes
     */
    private function parseMemInfo(): ?array
    {
        $content = @file_get_contents($this->procPath . '/meminfo');
        if ($content === false) {
            return null;
        }

        $values = [];
        if (preg_match_all('/^(\w+):\s+(\d+) kB$/m', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $values[$match[1]] = (int) $match[2] * 1024;
            }
        }

        return $values;
    }

    /**
     * @return array{rxBytes: int, txBytes: int}|null
     */
    private function networkStatus(): ?array
    {
        $content = @file_get_contents($this->procPath . '/net/dev');
        if ($content === false) {
            return null;
        }

        $rxBytes = 0;
        $txBytes = 0;
        $foundInterface = false;
        foreach (explode("\n", $content) as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }

            [$interface, $counters] = array_map('trim', explode(':', $line, 2));
            if ($interface === 'lo') {
                continue;
            }

            $values = preg_split('/\s+/', $counters);
            if (!is_array($values) || count($values) < 9 || !is_numeric($values[0]) || !is_numeric($values[8])) {
                continue;
            }

            $rxBytes += (int) $values[0];
            $txBytes += (int) $values[8];
            $foundInterface = true;
        }

        return $foundInterface ? ['rxBytes' => $rxBytes, 'txBytes' => $txBytes] : null;
    }

    /**
     * @return array{totalBytes: int, freeBytes: int, usedPercent: int}
     */
    private function diskStatus(): array
    {
        $totalBytes = (int) @disk_total_space($this->diskPath);
        $freeBytes = (int) @disk_free_space($this->diskPath);

        return [
            'totalBytes' => $totalBytes,
            'freeBytes' => $freeBytes,
            'usedPercent' => $totalBytes > 0 ? (int) round(100 * (1 - $freeBytes / $totalBytes)) : 0,
        ];
    }
}
