<?php

namespace App\Controller;

use App\Repository\KeyValueRepository;
use App\Service\CameraEventRateLimiter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class CameraEventController
{
    public function __construct(
        private readonly KeyValueRepository $keyValues,
        private readonly CameraEventRateLimiter $rateLimiter,
    ) {
    }

    #[Route('/api/camera/events', name: 'api_camera_events', methods: ['POST'])]
    #[IsGranted('ROLE_VIEWER')]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function __invoke(Request $request): Response
    {
        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonResponse(['error' => 'Malformed JSON body.'], Response::HTTP_BAD_REQUEST);
        }
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'A JSON object is required.'], Response::HTTP_BAD_REQUEST);
        }

        $allowed = ['camera', 'detectedAt', 'confidence'];
        $unknown = array_diff_key($payload, array_flip($allowed));
        if ($unknown !== []) {
            return new JsonResponse(['error' => 'Unknown keys: '.implode(',', array_keys($unknown))], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $camera = $payload['camera'] ?? null;
        $detectedAt = $payload['detectedAt'] ?? null;
        $confidence = $payload['confidence'] ?? null;

        if ($camera === null || !is_string($camera) || $camera === '') {
            return new JsonResponse(['error' => 'camera is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (strlen($camera) > 60) {
            return new JsonResponse(['error' => 'camera must be 60 characters or less.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($detectedAt === null || !is_string($detectedAt)) {
            return new JsonResponse(['error' => 'detectedAt is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $detected = new \DateTimeImmutable($detectedAt);
        } catch (\Exception) {
            return new JsonResponse(['error' => 'detectedAt is invalid.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $now = new \DateTimeImmutable();
        $futureDrift = $detected->getTimestamp() - $now->getTimestamp();
        if ($futureDrift > 300) {
            return new JsonResponse(['error' => 'detectedAt is too far in the future.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($confidence === null || !is_numeric($confidence)) {
            return new JsonResponse(['error' => 'confidence is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $confidence = (float) $confidence;
        if ($confidence < 0 || $confidence > 1) {
            return new JsonResponse(['error' => 'confidence must be between 0 and 1.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!$this->rateLimiter->reserve($camera)) {
            return new JsonResponse(['error' => 'Rate limit exceeded.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $snapshot = $this->keyValues->getSnapshot(\App\Enum\KeyValueKey::CameraMotion);
        $existing = $snapshot['value'] ?? null;
        if (!is_array($existing)) {
            $existing = [];
        }

        $existing[$camera] = [
            'detectedAt' => $detected->format(\DateTimeInterface::ATOM),
            'confidence' => $confidence,
        ];

        if (count($existing) > 20) {
            uasort($existing, static fn (array $a, array $b): int => strcmp($b['detectedAt'], $a['detectedAt']));
            $keys = array_slice(array_keys($existing), 0, 20, true);
            $existing = array_intersect_key($existing, array_flip($keys));
        }

        $this->keyValues->setValue(\App\Enum\KeyValueKey::CameraMotion, $existing);

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
