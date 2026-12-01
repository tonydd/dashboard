<?php

namespace App\Controller;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\DashboardSettingsService;
use App\Service\ServerMetricsService;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class AdminController extends AbstractController
{
    private const HEARTBEAT_STALE_SECONDS = 300;

    /** Values larger than this are shown read-only, never editable. */
    private const MAX_EDITABLE_JSON_LENGTH = 2000;

    private const PREVIEW_LENGTH = 400;

    /**
     * Feed freshness, same staleness thresholds as StatusController.
     *
     * @var array<string, array{label: string, staleAfter: int}>
     */
    private const FEEDS = [
        'solar' => ['label' => 'Solaire', 'staleAfter' => 300],
        'fuel' => ['label' => 'Carburant', 'staleAfter' => 10800],
        'thermor' => ['label' => 'Thermor', 'staleAfter' => 300],
        'waterQuality' => ['label' => 'Qualité de l’eau', 'staleAfter' => 93600],
    ];

    private const FEED_KEYS = [
        'solar' => KeyValueKey::Solar,
        'fuel' => KeyValueKey::Fuel,
        'thermor' => KeyValueKey::Thermor,
        'waterQuality' => KeyValueKey::WaterQuality,
    ];

    public function __construct(
        private readonly KeyValueRepository $keyValues,
        private readonly DashboardSettingsService $settings,
        private readonly ServerMetricsService $serverMetrics,
        private readonly ManagerRegistry $doctrine,
    ) {
    }

    #[Route('/ornithorynque', name: 'dashboard_admin', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $now = new \DateTimeImmutable();

        return $this->render('dashboard/admin.html.twig', [
            'server' => $this->serverLightStats(),
            'messenger' => $this->messengerStats($now),
            'feeds' => $this->feedsStats($now),
            'slideshowSettings' => $this->slideshowSettings(),
            'keyValueRows' => $this->keyValueRows(),
            'missingKeys' => $this->missingKeys(),
            'message' => (string) $request->query->get('message', ''),
            'error' => (string) $request->query->get('error', ''),
        ]);
    }

    #[Route('/ornithorynque/key-value', name: 'admin_key_value_save', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('admin_key_value', tokenKey: '_csrf_token')]
    public function saveKeyValue(Request $request): Response
    {
        $key = KeyValueKey::tryFrom((string) $request->request->get('key', ''));
        if ($key === null) {
            return $this->redirectToAdmin('error', 'Clé inconnue.');
        }

        if ((string) $request->request->get('action', 'save') === 'delete') {
            $this->removeByKey($key);

            return $this->redirectToAdmin('message', sprintf('Clé « %s » supprimée.', $key->value));
        }

        $raw = trim((string) $request->request->get('value', ''));
        if ($raw === '') {
            $this->keyValues->setValue($key, null);

            return $this->redirectToAdmin('message', sprintf('Clé « %s » enregistrée (valeur vide).', $key->value));
        }

        try {
            $value = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->redirectToAdmin('error', sprintf('« %s » : le contenu n’est pas du JSON valide.', $key->value));
        }

        if (self::isSlideshowDurationKey($key)
            && DashboardSettingsService::validateSlideshowSeconds($value) === null
        ) {
            return $this->redirectToAdmin('error', sprintf(
                '« %s » : nombre de secondes attendu entre %d et %d.',
                $key->value,
                DashboardSettingsService::MIN_SLIDESHOW_SECONDS,
                DashboardSettingsService::MAX_SLIDESHOW_SECONDS,
            ));
        }

        $this->keyValues->setValue($key, $value);

        return $this->redirectToAdmin('message', sprintf('Clé « %s » enregistrée.', $key->value));
    }

    private static function isSlideshowDurationKey(KeyValueKey $key): bool
    {
        return in_array($key, [
            KeyValueKey::DashboardSlideshowReturnSeconds,
            KeyValueKey::DashboardSlideshowDurationSeconds,
        ], true);
    }

    /**
     * Slideshow durations, always shown with their effective value even when
     * only the built-in default applies (nothing stored in KeyValue yet).
     *
     * @return list<array{key: string, label: string, hint: string, seconds: int, stored: bool}>
     */
    private function slideshowSettings(): array
    {
        $returnKey = KeyValueKey::DashboardSlideshowReturnSeconds;
        $durationKey = KeyValueKey::DashboardSlideshowDurationSeconds;

        return [
            [
                'key' => $returnKey->value,
                'label' => 'Tablette → Slideshow',
                'hint' => 'Temps d’inactivité sur /tablet avant de passer au slideshow.',
                'seconds' => $this->settings->slideshowReturnSeconds(),
                'stored' => is_int($this->keyValues->getValue($returnKey)),
            ],
            [
                'key' => $durationKey->value,
                'label' => 'Slideshow → Tablette',
                'hint' => 'Durée d’affichage du slideshow avant retour sur /tablet.',
                'seconds' => $this->settings->slideshowDurationSeconds(),
                'stored' => is_int($this->keyValues->getValue($durationKey)),
            ],
        ];
    }

    private function redirectToAdmin(string $flashType, string $message): Response
    {
        return $this->redirectToRoute('dashboard_admin', [$flashType => $message]);
    }

    /**
     * @return array{load1: ?float, cores: ?int, cpuTempCelsius: ?float, memoryUsedPercent: ?int, uptimeDays: ?int}
     */
    private function serverLightStats(): array
    {
        $snapshot = $this->serverMetrics->collectSnapshot();

        return [
            'load1' => $snapshot['loadAvg'][0] ?? null,
            'cores' => $snapshot['cores'] ?? null,
            'cpuTempCelsius' => $snapshot['cpuTempCelsius'] ?? null,
            'memoryUsedPercent' => is_array($snapshot['memory'] ?? null)
                ? ($snapshot['memory']['usedPercent'] ?? null)
                : null,
            'uptimeDays' => isset($snapshot['uptimeSeconds']) && is_numeric($snapshot['uptimeSeconds'])
                ? (int) floor(((int) $snapshot['uptimeSeconds']) / 86400)
                : null,
        ];
    }

    /**
     * @return array{ageSeconds: ?int, alive: bool}
     */
    private function messengerStats(\DateTimeImmutable $now): array
    {
        $raw = $this->keyValues->getValue(KeyValueKey::MessengerHeartbeat);
        $heartbeat = is_string($raw)
            ? \DateTimeImmutable::createFromFormat(DATE_ATOM, $raw)
            : false;
        $ageSeconds = $heartbeat instanceof \DateTimeImmutable
            ? max(0, $now->getTimestamp() - $heartbeat->getTimestamp())
            : null;

        return [
            'ageSeconds' => $ageSeconds,
            'alive' => $ageSeconds !== null && $ageSeconds <= self::HEARTBEAT_STALE_SECONDS,
        ];
    }

    /**
     * @return list<array{label: string, ageSeconds: ?int, stale: bool}>
     */
    private function feedsStats(\DateTimeImmutable $now): array
    {
        $feeds = [];
        foreach (self::FEEDS as $name => $config) {
            $updatedAt = $this->keyValues->getUpdatedAt(self::FEED_KEYS[$name]);
            $ageSeconds = $updatedAt !== null
                ? max(0, $now->getTimestamp() - $updatedAt->getTimestamp())
                : null;

            $feeds[] = [
                'label' => $config['label'],
                'ageSeconds' => $ageSeconds,
                'stale' => $ageSeconds === null || $ageSeconds > $config['staleAfter'],
            ];
        }

        return $feeds;
    }

    /**
     * @return list<array{key: string, updatedAt: ?\DateTimeInterface, json: string, editable: bool, rows: int}>
     */
    private function keyValueRows(): array
    {
        $rows = [];
        foreach ($this->keyValues->findBy([], ['key' => 'ASC']) as $keyValue) {
            $key = $keyValue->getKey();
            if ($key === null) {
                continue;
            }

            $encoded = json_encode(
                $keyValue->getValue(),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
            if ($encoded === false) {
                $encoded = '// valeur non sérialisable';
            }

            $editable = strlen($encoded) <= self::MAX_EDITABLE_JSON_LENGTH;
            $rows[] = [
                'key' => $key->value,
                'updatedAt' => $keyValue->getUpdatedAt(),
                'json' => $editable ? $encoded : mb_substr($encoded, 0, self::PREVIEW_LENGTH) . "\n…",
                'editable' => $editable,
                'rows' => $editable ? min(16, max(3, substr_count($encoded, "\n") + 1)) : 8,
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function missingKeys(): array
    {
        $existing = [];
        foreach ($this->keyValues->findAll() as $keyValue) {
            if ($keyValue->getKey() !== null) {
                $existing[$keyValue->getKey()->value] = true;
            }
        }

        $missing = [];
        foreach (KeyValueKey::cases() as $case) {
            if (!isset($existing[$case->value])) {
                $missing[] = $case->value;
            }
        }

        return $missing;
    }

    private function removeByKey(KeyValueKey $key): void
    {
        $entityManager = $this->doctrine->getManager();
        foreach ($this->keyValues->findBy(['key' => $key]) as $keyValue) {
            $entityManager->remove($keyValue);
        }
        $entityManager->flush();
    }
}
