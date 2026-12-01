<?php

namespace App\Controller;

use App\Service\ManualPushRateLimiter;
use App\Service\ManualPushTargets;
use App\Service\NotificationQueue;
use App\Service\WebPushSender;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class ManualPushController extends AbstractController
{
    public function __construct(
        private readonly ManualPushTargets $targets,
        private readonly ManualPushRateLimiter $limiter,
        private readonly NotificationQueue $queue,
        private readonly WebPushSender $sender,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/api/push/send', name: 'api_push_send', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function send(Request $request): JsonResponse
    {
        if (strlen($request->getContent()) > 4096) {
            return $this->json(['error' => 'Notification trop volumineuse.'], 413);
        }
        try {
            $data = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(['error' => 'JSON invalide.'], 400);
        }
        if (!is_array($data) || array_diff(array_keys($data), ['title', 'message'])
            || !self::validText($data['title'] ?? null, 120, false)
            || !self::validText($data['message'] ?? null, 1024, true)) {
            return $this->json(['error' => 'Titre ou message invalide.'], 422);
        }
        $reservation = null;
        try {
            $this->connection->beginTransaction();
            $targets = $this->targets->resolveLocked(
                $this->connection,
                $request->headers->get('X-Push-Installation', ''),
                $request->headers->get('X-Push-Credential', ''),
            );
            if ($targets === null) {
                $this->connection->rollBack();
                return $this->json(['error' => 'Activez cet appareil avant de transmettre une notification.'], 403);
            }
            if ($targets === []) {
                $this->connection->rollBack();
                return $this->json(['error' => 'Aucun autre appareil actif.'], 409);
            }
            if (!$this->sender->isConfigured()) {
                $this->connection->rollBack();
                return $this->json(['error' => 'Envoi de notifications indisponible.'], 503);
            }
            $reservation = $this->limiter->reserve();
            if ($reservation === null) {
                $this->connection->rollBack();
                return $this->json(['error' => 'Trop de notifications. Réessayez plus tard.'], 429);
            }
            $this->queue->enqueue(bin2hex(random_bytes(32)), 'manual', $data['title'], $data['message'], $targets);
            $this->connection->commit();
        } catch (\Throwable) {
            if ($this->connection->isTransactionActive()) {
                try {
                    $this->connection->rollBack();
                } catch (\Throwable) {
                    $this->logger->error('Unable to roll back notification creation.');
                }
            }
            if ($reservation !== null) {
                try {
                    $this->limiter->release($reservation);
                } catch (\Throwable) {
                    $this->logger->error('Unable to release notification rate limit.');
                }
            }
            $this->logger->error('Unable to queue notification.');
            return $this->json(['error' => 'Envoi de notifications indisponible.'], 503);
        }

        return $this->json(['status' => 'accepted'], 202);
    }

    private static function validText(mixed $value, int $maxBytes, bool $multiline): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= $maxBytes
            && mb_check_encoding($value, 'UTF-8')
            && !preg_match($multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/', $value);
    }
}
