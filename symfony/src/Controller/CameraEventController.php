<?php

namespace App\Controller;

use App\Entity\CameraEvent;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Scheduler\Message\NotificationSweepMessage;
use App\Service\CameraEventRateLimiter;
use App\Service\CameraEventRetention;
use App\Service\CameraMediaStorage;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Motion incidents reported by a camera node.
 *
 * The snapshot is optional: without it the endpoint keeps its original 204 (no
 * body, no clip possible) so older clients stay compatible. With a snapshot the
 * event is stored and the 201 body carries the id the client uses to upload the
 * MP4 clip of the same incident.
 */
class CameraEventController
{
    /** A downscaled 640x480 JPEG is 30-80 KB; this cap only rejects abuse. */
    private const MAX_SNAPSHOT_BYTES = 400 * 1024;

    /**
     * Delay before the second sweep of the same event, in milliseconds. The rule
     * sweep creates the deliveries during the first pass and the delivery sweep
     * selects its batch before that, so a single run can never send them.
     */
    private const NOTIFY_FOLLOW_UP_DELAY_MS = 3000;

    public function __construct(
        private readonly KeyValueRepository $keyValues,
        private readonly CameraEventRateLimiter $rateLimiter,
        private readonly EntityManagerInterface $entityManager,
        private readonly CameraMediaStorage $storage,
        private readonly CameraEventRetention $retention,
        private readonly LoggerInterface $logger,
        private readonly MessageBusInterface $messageBus,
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

        $allowed = ['camera', 'detectedAt', 'confidence', 'snapshot'];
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

        $jpeg = null;
        if (array_key_exists('snapshot', $payload) && $payload['snapshot'] !== null) {
            $snapshot = $payload['snapshot'];
            if (!is_string($snapshot) || $snapshot === '') {
                return new JsonResponse(['error' => 'snapshot must be a base64 encoded JPEG.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $decoded = base64_decode($snapshot, true);
            if ($decoded === false || $decoded === '' || !str_starts_with($decoded, "\xFF\xD8\xFF")) {
                return new JsonResponse(['error' => 'snapshot must be a base64 encoded JPEG.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (strlen($decoded) > self::MAX_SNAPSHOT_BYTES) {
                return new JsonResponse(['error' => 'snapshot is too large (400 KB max).'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $jpeg = $decoded;
        }

        if (!$this->rateLimiter->reserve($camera)) {
            return new JsonResponse(['error' => 'Rate limit exceeded.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $event = new CameraEvent($camera, $detected, $confidence);
        $this->entityManager->persist($event);
        $this->entityManager->flush();

        $snapshotStored = false;
        if ($jpeg !== null) {
            try {
                $event->setSnapshotPath($this->storage->storeSnapshot($event, $jpeg))
                    ->setSnapshotBytes(strlen($jpeg));
                $this->entityManager->flush();
                $snapshotStored = true;
            } catch (\RuntimeException $exception) {
                // The incident stays recorded without its thumbnail: losing the
                // event because a volume is read-only would be worse.
                $this->logger->warning('Cliché d’événement non enregistré', ['exception' => $exception]);
            }
        }

        $snapshot = $this->keyValues->getSnapshot(KeyValueKey::CameraMotion);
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

        $this->keyValues->setValue(KeyValueKey::CameraMotion, $existing);

        $this->notifyImmediately();
        $this->pruneQuietly();

        if ($jpeg === null) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        return new JsonResponse(
            [
                'id' => $event->getId(),
                'snapshot' => $snapshotStored,
            ],
            Response::HTTP_CREATED,
        );
    }

    /**
     * The notification sweep runs on a one-minute cron: a motion reported now would
     * reach the push devices up to a minute later. Dispatching it here makes the
     * push leave in seconds. The delayed copy is not a retry: it is what actually
     * sends, because the delivery batch is selected before the rule sweep of the
     * same run inserts it. The rule sweep itself is idempotent (previous_match and
     * previous_subject), so the second pass creates no duplicate occurrence.
     */
    private function notifyImmediately(): void
    {
        try {
            $this->messageBus->dispatch(new NotificationSweepMessage());
            $this->messageBus->dispatch(
                new NotificationSweepMessage(),
                [new DelayStamp(self::NOTIFY_FOLLOW_UP_DELAY_MS)],
            );
        } catch (\Throwable $exception) {
            // A transport hiccup must not cost the caller its event: the cron sweep
            // still picks the motion up within a minute.
            $this->logger->warning('Déclenchement immédiat des notifications impossible', ['exception' => $exception]);
        }
    }

    private function pruneQuietly(): void
    {
        try {
            $this->retention->enforceMediaBudget();
        } catch (\Throwable $exception) {
            $this->logger->warning('Purge des événements caméra impossible', ['exception' => $exception]);
        }
    }
}
