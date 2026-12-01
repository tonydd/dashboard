<?php

namespace App\Controller;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\HeatingService;
use App\Service\HeatingStream;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api')]
class HomeController extends AbstractController
{
    /**
     * Upper bound on states per push; the collector filters by domains, so a
     * payload well above the number of climate entities signals a mistake.
     */
    private const MAX_STATES = 500;

    public function __construct(
        private readonly HeatingService $heatingService,
        private readonly string $homePushToken,
    ) {
    }

    /**
     * Ingestion point for the local ha-collector: it forwards the Home
     * Assistant /api/states output, authenticated by a bearer token. The
     * payload is generic so future Home Assistant integrations need no new
     * endpoint.
     */
    #[Route('/home/states', name: 'api_home_states', methods: ['POST'])]
    public function recordStates(Request $request): JsonResponse
    {
        if ($response = $this->authorizePush($request)) {
            return $response;
        }

        $payload = json_decode($request->getContent(), true);
        $states = is_array($payload) ? ($payload['states'] ?? null) : null;
        if (!is_array($states) || $states === [] || count($states) > self::MAX_STATES) {
            return $this->json(
                ['error' => sprintf(
                    'A JSON payload with a non-empty states array (at most %d entries) is required.',
                    self::MAX_STATES,
                )],
                JsonResponse::HTTP_BAD_REQUEST,
            );
        }

        foreach ($states as $state) {
            if (!$this->isValidState($state)) {
                return $this->json(
                    ['error' => 'Each state must be an object with a non-empty entity_id string, a state string and an optional attributes object.'],
                    JsonResponse::HTTP_BAD_REQUEST,
                );
            }
        }

        $this->heatingService->recordStates($states);

        return $this->json(['status' => 'recorded'], JsonResponse::HTTP_ACCEPTED);
    }

    /**
     * Current heating summary (one room per climate entity) as consumed by
     * the tablet widget. Kept under the same firewall as the other /api read
     * endpoints.
     */
    #[Route('/heating', name: 'api_heating', methods: ['GET'])]
    public function heating(KeyValueRepository $keyValueRepository): JsonResponse
    {
        return $this->json($keyValueRepository->getValue(KeyValueKey::Heating) ?? []);
    }

    /**
     * Server-sent events feed for the dashboard tablet: pushes the heating
     * summary every time the collector records a change. See SolarController
     * for the stream lifecycle notes.
     */
    #[Route('/heating/stream', name: 'api_heating_stream', methods: ['GET'])]
    public function streamHeating(Request $request, HeatingStream $heatingStream): StreamedResponse
    {
        // Release the session lock: the stream outlives the request lifecycle
        // and must not block the dashboard's other API calls.
        $request->getSession()->save();

        $response = new StreamedResponse(function () use ($heatingStream): void {
            $heatingStream->run(function (string $chunk): void {
                echo $chunk;
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            });
        });
        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    private function isValidState(mixed $state): bool
    {
        if (!is_array($state)) {
            return false;
        }

        $entityId = $state['entity_id'] ?? null;
        if (!is_string($entityId) || $entityId === '' || !str_contains($entityId, '.')) {
            return false;
        }

        if (!is_string($state['state'] ?? null)) {
            return false;
        }

        return ($state['attributes'] ?? null) === null || is_array($state['attributes']);
    }

    private function authorizePush(Request $request): ?JsonResponse
    {
        if ($this->homePushToken === '') {
            return $this->json(['error' => 'Home push is not configured.'], JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        $authorization = $request->headers->get('Authorization', '');
        if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)
            || !hash_equals($this->homePushToken, $matches[1])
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
