<?php

namespace App\Controller;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\DashboardFeedService;
use App\Service\DashboardSettingsService;
use App\Service\TabletBackgroundService;
use App\Service\ThermorScheduleService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class DashboardController extends AbstractController
{
    public function __construct(
        private readonly KeyValueRepository $keyValues,
        private readonly string $fuelStationName,
        private readonly DashboardSettingsService $settings,
        private readonly DashboardFeedService $feeds,
        private readonly TabletBackgroundService $tabletBackgrounds,
        private readonly ThermorScheduleService $thermorSchedule,
    ) {
    }

    #[Route('/', name: 'dashboard_root')]
    public function root(): Response
    {
        return $this->redirectToRoute('dashboard_tablet');
    }

    #[Route('/tablet', name: 'dashboard_tablet', methods: ['GET'])]
    public function tablet(): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        return $this->render('dashboard/tablet.html.twig', $this->dashboardData());
    }

    #[Route('/slideshow', name: 'dashboard_slideshow', methods: ['GET'])]
    public function slideshow(): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        return $this->render('dashboard/slideshow.html.twig', [
            'slideshowDurationSeconds' => $this->settings->slideshowDurationSeconds(),
        ]);
    }

    #[Route('/api/weather', name: 'api_weather', methods: ['GET'])]
    public function weather(): JsonResponse
    {
        if (!$this->feeds->isWeatherConfigured()) {
            return $this->json(['error' => 'La météo n’est pas configurée.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $weather = $this->feeds->weather();

        return $weather === null
            ? $this->json(['error' => 'La météo est momentanément indisponible.'], Response::HTTP_SERVICE_UNAVAILABLE)
            : $this->json($weather);
    }

    #[Route('/api/news', name: 'api_news', methods: ['GET'])]
    public function news(): JsonResponse
    {
        $news = $this->feeds->news();

        return $news === null
            ? $this->json(['error' => 'Les actualités sont momentanément indisponibles.'], Response::HTTP_SERVICE_UNAVAILABLE)
            : $this->json(['items' => $news]);
    }

    #[Route('/api/dashboard/settings/slideshow-return', name: 'api_dashboard_slideshow_return', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function setSlideshowReturnDuration(Request $request): JsonResponse
    {
        return $this->updateSlideshowSecondsSetting(
            $request,
            fn (int $seconds) => $this->settings->setSlideshowReturnSeconds($seconds),
        );
    }

    #[Route('/api/dashboard/settings/slideshow-duration', name: 'api_dashboard_slideshow_duration', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function setSlideshowDuration(Request $request): JsonResponse
    {
        return $this->updateSlideshowSecondsSetting(
            $request,
            fn (int $seconds) => $this->settings->setSlideshowDurationSeconds($seconds),
        );
    }

    private function updateSlideshowSecondsSetting(Request $request, callable $setter): JsonResponse
    {
        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(['error' => 'A JSON object with an integer seconds value is required.'], Response::HTTP_BAD_REQUEST);
        }

        $seconds = is_array($payload) ? ($payload['seconds'] ?? null) : null;
        $validated = DashboardSettingsService::validateSlideshowSeconds($seconds);
        if ($validated === null) {
            return $this->json([
                'error' => sprintf(
                    'seconds must be an integer between %d and %d.',
                    DashboardSettingsService::MIN_SLIDESHOW_SECONDS,
                    DashboardSettingsService::MAX_SLIDESHOW_SECONDS,
                ),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $setter($validated);

        return $this->json(['seconds' => $validated]);
    }

    private function dashboardData(): array
    {
        $thermor = $this->keyValues->getValue(KeyValueKey::Thermor) ?? [];
        if (is_array($thermor) && !empty($thermor['absenceMode'])) {
            $thermor['nextHeatingSlot'] = $this->thermorSchedule->nextOffPeakLabel();
        }

        return [
            'solar' => $this->keyValues->getValue(KeyValueKey::Solar) ?? [],
            'solarForecast' => $this->keyValues->getValue(KeyValueKey::SolarForecast) ?? [],
            'solarForecastAdvice' => $this->keyValues->getValue(KeyValueKey::SolarForecastAdvice) ?? [],
            'thermor' => $thermor,
            'heating' => $this->keyValues->getValue(KeyValueKey::Heating) ?? [],
            'waterQuality' => $this->keyValues->getValue(KeyValueKey::WaterQuality) ?? [],
            'airQuality' => $this->keyValues->getValue(KeyValueKey::AirQuality) ?? [],
            'fuel' => $this->keyValues->getValue(KeyValueKey::Fuel) ?? [],
            'fuelStationName' => $this->fuelStationName,
            'slideshowReturnSeconds' => $this->settings->slideshowReturnSeconds(),
            'tabletBackgroundUrl' => $this->tabletBackgroundUrl(),
        ];
    }

    private function tabletBackgroundUrl(): ?string
    {
        if ($this->tabletBackgrounds->get() === null) {
            return null;
        }

        $url = $this->generateUrl('api_tablet_background_image');
        $updatedAt = $this->keyValues->getUpdatedAt(KeyValueKey::TabletBackground);

        return $updatedAt === null ? $url : sprintf('%s?v=%d', $url, $updatedAt->getTimestamp());
    }

}
