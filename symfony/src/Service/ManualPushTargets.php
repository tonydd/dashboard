<?php

namespace App\Service;

use App\Repository\PushDeviceRepository;
use Doctrine\DBAL\Connection;

class ManualPushTargets
{
    public function __construct(
        private readonly PushDeviceService $devices,
        private readonly PushDeviceRepository $repository,
    ) {
    }

    public function resolve(string $installation, string $credential): ?array
    {
        $sender = $this->devices->authenticate($installation, $credential);
        if ($sender === null || !$sender->isActive()) {
            return null;
        }

        return $this->repository->createQueryBuilder('device')
            ->where('device.active = :active')
            ->andWhere('device.id != :sender')
            ->setParameter('active', true)
            ->setParameter('sender', $sender->getId())
            ->getQuery()->getResult();
    }

    /** @return list<int>|null */
    public function resolveLocked(Connection $connection, string $installation, string $credential): ?array
    {
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('Target selection requires a transaction.');
        }
        if (!preg_match('/\A[a-f0-9]{64}\z/', $installation) || !preg_match('/\A[a-f0-9]{64}\z/', $credential)) {
            return null;
        }
        $devices = $connection->fetchAllAssociative('SELECT id, installation_id, credential_hash FROM push_device WHERE active = 1 ORDER BY id FOR UPDATE');
        $sender = null;
        foreach ($devices as $device) {
            if ($device['installation_id'] === $installation && hash_equals($device['credential_hash'], hash('sha256', $credential))) {
                $sender = (int) $device['id'];
                break;
            }
        }
        if ($sender === null) {
            return null;
        }

        return array_values(array_map(
            static fn (array $device): int => (int) $device['id'],
            array_filter($devices, static fn (array $device): bool => (int) $device['id'] !== $sender),
        ));
    }
}
