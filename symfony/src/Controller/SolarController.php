<?php

namespace App\Controller;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\SolarService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
        if (!is_array($payload) || !array_key_exists('ac_power', $payload) || !is_numeric($payload['ac_power'])) {
            return $this->json(
                ['error' => 'A JSON payload with a numeric ac_power value is required.'],
                JsonResponse::HTTP_BAD_REQUEST,
            );
        }

        if (!$this->solarService->isSolarProductionPeriod()) {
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
