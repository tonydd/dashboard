<?php

namespace App\Controller;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\SolarService;
use App\Service\SolarStream;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/solar')]
class SolarController extends AbstractController
{
    public function __construct(
        private readonly SolarService $solarService,
        private readonly string $solarPushToken,
    ) {
    }

    #[Route('', methods: ['GET'])]
    public function __invoke(KeyValueRepository $keyValueRepository): JsonResponse
    {
        return $this->json($keyValueRepository->getValue(KeyValueKey::Solar) ?? []);
    }

    /**
     * Forecast of the expected PV production (forecast.solar), refreshed
     * once a day at 04:30 by the scheduler (SolarForecastHandler) — it is
     * the daily fallback of the advice endpoint below, not the primary
     * forecast anymore. Same read-only firewall as the current production
     * above.
     */
    #[Route('/forecast', name: 'api_solar_forecast', methods: ['GET'])]
    public function forecast(KeyValueRepository $keyValueRepository): JsonResponse
    {
        return $this->json($keyValueRepository->getValue(KeyValueKey::SolarForecast) ?? []);
    }

    /**
     * Daily solar production forecast (kWh): physics baseline refined by the
     * local LLM, computed once a day at 04:45 (SolarForecastAdviceHandler)
     * and refreshed by the tablet every 15 minutes. Read-only, same firewall
     * as the other /api endpoints.
     */
    #[Route('/forecast/advice', name: 'api_solar_forecast_advice', methods: ['GET'])]
    public function forecastAdvice(KeyValueRepository $keyValueRepository): JsonResponse
    {
        return $this->json($keyValueRepository->getValue(KeyValueKey::SolarForecastAdvice) ?? []);
    }

    /**
     * Server-sent events feed for the dashboard tablet: pushes the stored
     * production value every time it changes (the local collector records it
     * every few seconds). Kept under the same firewall as the other /api
     * read endpoints.
     */
    #[Route('/stream', name: 'api_solar_stream', methods: ['GET'])]
    public function streamProduction(Request $request, SolarStream $solarStream): StreamedResponse
    {
        // Release the session lock: the stream outlives the request lifecycle
        // and must not block the dashboard's other API calls.
        $request->getSession()->save();

        $response = new StreamedResponse(function () use ($solarStream): void {
            $solarStream->run(function (string $chunk): void {
                echo $chunk;
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            });
        });
        // X-Accel-Buffering is harmless behind Apache but keeps the stream
        // unbuffered if the deployment ever gains an nginx layer.
        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    /**
     * Ingestion point for the local TinyTuya collector: it pushes the same
     * normalized JSON it publishes to MQTT, authenticated by a bearer token.
     */
    #[Route('/measurements', methods: ['POST'])]
    public function recordMeasurement(Request $request): JsonResponse
    {
        if ($response = $this->authorizePush($request)) {
            return $response;
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || (array_key_exists('available', $payload) && !is_bool($payload['available']))) {
            return $this->json(['error' => 'A JSON object with a boolean availability is required.'], JsonResponse::HTTP_BAD_REQUEST);
        }

        if (($payload['available'] ?? null) === false) {
            if (array_key_exists('ac_power', $payload)) {
                return $this->json(['error' => 'An unavailable inverter cannot provide a power measurement.'], JsonResponse::HTTP_BAD_REQUEST);
            }
            $this->solarService->markUnavailable();

            return $this->json(['status' => 'unavailable'], JsonResponse::HTTP_ACCEPTED);
        }

        if (!array_key_exists('ac_power', $payload) || !is_numeric($payload['ac_power']) || !is_finite((float) $payload['ac_power'])) {
            return $this->json(
                ['error' => 'A JSON payload with a numeric ac_power value is required.'],
                JsonResponse::HTTP_BAD_REQUEST,
            );
        }

        if (!$this->solarService->isSolarProductionPeriod()) {
            if (($payload['available'] ?? null) === true) {
                $this->solarService->recordCurrentProduction((float) $payload['ac_power']);

                return $this->json(['status' => 'current'], JsonResponse::HTTP_ACCEPTED);
            }

            return $this->json(['status' => 'ignored_outside_production_period']);
        }

        $this->solarService->recordProduction((float) $payload['ac_power']);

        return $this->json(['status' => 'recorded'], JsonResponse::HTTP_ACCEPTED);
    }

    private function authorizePush(Request $request): ?JsonResponse
    {
        if ($this->solarPushToken === '') {
            return $this->json(['error' => 'Solar push is not configured.'], JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        $authorization = $request->headers->get('Authorization', '');
        if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)
            || !hash_equals($this->solarPushToken, $matches[1])
        ) {
            return $this->json(
                ['error' => 'A valid Bearer token is required.'],
                JsonResponse::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => 'Bearer'],
            );
        }

        return null;
    }
}
