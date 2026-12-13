<?php

namespace App\Controller;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\DashboardFeedService;
use App\Service\DockerStatsService;
use App\Service\ServerMetricsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class StatusController extends AbstractController
{
    private const FEEDS = [
        'solar' => [KeyValueKey::Solar, 300],
        'fuel' => [KeyValueKey::Fuel, 10800],
        'thermor' => [KeyValueKey::Thermor, 1200], // relevé toutes les 15 min
        'waterQuality' => [KeyValueKey::WaterQuality, 93600],
    ];

    // The scheduler emits messages every minute; beyond this the consumer is dead.
    private const HEARTBEAT_STALE_SECONDS = 300;
    private const CAMERA_WS_TIMEOUT_SECONDS = 1.0;

    public function __construct(
        private readonly KeyValueRepository $keyValues,
        private readonly DashboardFeedService $feeds,
        private readonly ServerMetricsService $serverMetrics,
        private readonly DockerStatsService $dockerStats,
        private readonly string $atlanticTokenUrl,
        private readonly string $atlanticTokenAuthorization,
        private readonly string $atlanticUsername,
        private readonly string $atlanticPassword,
        private readonly string $cameraWsInternalHost,
        private readonly int $cameraWsInternalPort,
    ) {
    }

    #[Route('/status', name: 'dashboard_status', methods: ['GET'])]
    public function status(): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        return $this->render('dashboard/status.html.twig');
    }

    #[Route('/api/status', name: 'api_status', methods: ['GET'])]
    public function apiStatus(): JsonResponse
    {
        $now = new \DateTimeImmutable();

        return $this->json([
            'now' => $now->format(DATE_ATOM),
            'server' => $this->serverMetrics->collectSnapshot(),
            'docker' => $this->dockerStats->getStats(),
            'messenger' => $this->messengerStatus($now),
            'cameraWs' => $this->cameraWsStatus(),
            'config' => [
                'weather' => $this->feeds->isWeatherConfigured(),
                'thermor' => $this->isThermorConfigured(),
            ],
            'feeds' => $this->feedsStatus($now),
        ]);
    }

    #[Route('/api/status/history', name: 'api_status_history', methods: ['GET'])]
    public function apiStatusHistory(Request $request): JsonResponse
    {
        $days = $request->query->getInt('days', ServerMetricsService::RETENTION_DAYS);

        return $this->json($this->serverMetrics->history($days));
    }

    /**
     * @return array{lastHeartbeat: ?string, ageSeconds: ?int, alive: bool}
     */
    private function messengerStatus(\DateTimeImmutable $now): array
    {
        $raw = $this->keyValues->getValue(KeyValueKey::MessengerHeartbeat);
        $heartbeat = is_string($raw)
            ? \DateTimeImmutable::createFromFormat(DATE_ATOM, $raw)
            : false;
        $ageSeconds = $heartbeat instanceof \DateTimeImmutable
            ? max(0, $now->getTimestamp() - $heartbeat->getTimestamp())
            : null;

        return [
            'lastHeartbeat' => $heartbeat instanceof \DateTimeImmutable ? $heartbeat->format(DATE_ATOM) : null,
            'ageSeconds' => $ageSeconds,
            'alive' => $ageSeconds !== null && $ageSeconds <= self::HEARTBEAT_STALE_SECONDS,
        ];
    }

    /**
     * @return array{target: string, reachable: bool}
     */
    private function cameraWsStatus(): array
    {
        $target = sprintf('%s:%d', $this->cameraWsInternalHost, $this->cameraWsInternalPort);
        $socket = @fsockopen($this->cameraWsInternalHost, $this->cameraWsInternalPort, $errno, $errstr, self::CAMERA_WS_TIMEOUT_SECONDS);
        $reachable = is_resource($socket);
        if ($reachable) {
            fclose($socket);
        }

        return ['target' => $target, 'reachable' => $reachable];
    }

    private function isThermorConfigured(): bool
    {
        return $this->atlanticTokenUrl !== ''
            && $this->atlanticTokenAuthorization !== ''
            && $this->atlanticUsername !== ''
            && $this->atlanticPassword !== '';
    }

    /**
     * @return array<string, array{ageSeconds: ?int, staleAfterSeconds: int}>
     */
    private function feedsStatus(\DateTimeImmutable $now): array
    {
        $feeds = [];
        foreach (self::FEEDS as $name => [$key, $staleAfterSeconds]) {
            $updatedAt = $this->keyValues->getUpdatedAt($key);
            $feeds[$name] = [
                'ageSeconds' => $updatedAt === null
                    ? null
                    : max(0, $now->getTimestamp() - $updatedAt->getTimestamp()),
                'staleAfterSeconds' => $staleAfterSeconds,
            ];
        }

        return $feeds;
    }
}
