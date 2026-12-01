<?php

namespace App\Service;

use App\Entity\NotificationDelivery;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

class NotificationDeliveryProcessor
{
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly WebPushSender $sender,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function process(int $id): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $date = $now->format('Y-m-d H:i:s');
        $token = bin2hex(random_bytes(32));
        $claimed = $this->connection->executeStatement(
            "UPDATE notification_delivery SET status = 'processing', attempts = attempts + 1, claim_token = ?, claimed_until = ? WHERE id = ? AND attempts < ? AND ((status = 'pending' AND available_at <= ?) OR (status = 'processing' AND claimed_until <= ?))",
            [$token, $now->modify('+5 minutes')->format('Y-m-d H:i:s'), $id, self::MAX_ATTEMPTS, $date, $date],
        );
        if ($claimed !== 1) {
            return;
        }

        $delivery = $this->entityManager->find(NotificationDelivery::class, $id);
        if ($delivery === null) {
            return;
        }
        $this->entityManager->refresh($delivery);
        $device = $delivery->getDevice();
        $occurrence = $delivery->getOccurrence();
        $this->entityManager->refresh($device);
        $this->entityManager->refresh($occurrence);
        $endpointHash = $device->getEndpointHash();
        $keysHash = $device->getSubscriptionKeysHash();
        if (!$device->isActive()) {
            $result = 'inactive';
        } else {
            try {
                $result = $this->sender->send($device, $occurrence);
            } catch (\Throwable) {
                $this->logger->error('Push notification transport failed unexpectedly.', ['delivery_id' => $id]);
                $result = 'temporary';
            }
        }
        if (!in_array($result, ['accepted', 'expired', 'temporary', 'failed', 'inactive'], true)) {
            $this->logger->error('Push notification transport returned an invalid result.', ['delivery_id' => $id]);
            $result = 'failed';
        }
        $finishedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $retry = $result === 'temporary' && $delivery->getAttempts() < self::MAX_ATTEMPTS;
        $status = $retry ? 'pending' : ($result === 'temporary' ? 'failed' : $result);
        $this->connection->beginTransaction();
        try {
            $updated = $this->connection->executeStatement(
                'UPDATE notification_delivery SET status = ?, available_at = ?, claim_token = NULL, claimed_until = NULL, finished_at = ?, error_code = ? WHERE id = ? AND status = ? AND claim_token = ?',
                [
                    $status,
                    $finishedAt->modify('+'.(2 ** $delivery->getAttempts()).' minutes')->format('Y-m-d H:i:s'),
                    $retry ? null : $finishedAt->format('Y-m-d H:i:s'),
                    in_array($result, ['temporary', 'failed', 'expired'], true) ? $result : null,
                    $id, 'processing', $token,
                ],
            );
            if ($updated === 1 && $result === 'expired') {
                $this->connection->executeStatement(
                    'UPDATE push_device SET active = 0, updated_at = ? WHERE id = ? AND endpoint_hash = ? AND subscription_keys_hash = ?',
                    [$finishedAt->format('Y-m-d H:i:s'), $device->getId(), $endpointHash, $keysHash],
                );
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
        if ($updated === 1 && !$retry && in_array($status, ['failed', 'expired'], true)) {
            $this->logger->warning('Push notification delivery failed.', ['delivery_id' => $id, 'reason' => $status]);
        }
    }
}
