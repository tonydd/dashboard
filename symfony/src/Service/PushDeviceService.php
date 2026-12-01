<?php

namespace App\Service;

use App\Entity\PushDevice;
use App\Repository\PushDeviceRepository;
use Doctrine\ORM\EntityManagerInterface;

class PushDeviceService
{
    public function __construct(
        private readonly PushDeviceRepository $devices,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function authenticate(string $installation, string $credential): ?PushDevice
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $installation) || !preg_match('/\A[a-f0-9]{64}\z/', $credential)) {
            return null;
        }

        $device = $this->devices->findOneBy(['installationId' => $installation]);

        return $device !== null && hash_equals($device->getCredentialHash(), hash('sha256', $credential)) ? $device : null;
    }

    public function register(string $installation, string $credential, string $name, array $subscription, bool $activate): PushDevice
    {
        $device = $this->authenticate($installation, $credential);
        if ($device === null && $this->devices->findOneBy(['installationId' => $installation]) !== null) {
            throw new \DomainException('Identité de cet appareil invalide.');
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ($device === null) {
            $device = (new PushDevice())
                ->setInstallationId($installation)
                ->setCredentialHash(hash('sha256', $credential))
                ->setCreatedAt($now);
            $this->entityManager->persist($device);
        }
        $device->setName($name)
            ->setEndpoint($subscription['endpoint'])
            ->setPublicKey($subscription['keys']['p256dh'])
            ->setAuthToken($subscription['keys']['auth'])
            ->setContentEncoding('aes128gcm')
            ->setUpdatedAt($now);
        if ($activate) {
            $device->setActive(true);
        }
        $this->entityManager->flush();

        return $device;
    }

    public function revoke(PushDevice $device): void
    {
        $device->setActive(false)->setUpdatedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->entityManager->flush();
    }

    public function rename(PushDevice $device, string $name): void
    {
        $device->setName($name)->setUpdatedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->entityManager->flush();
    }

    public static function validName(mixed $name): bool
    {
        return is_string($name) && trim($name) !== '' && mb_strlen($name) <= 120 && !preg_match('/[\x00-\x1f\x7f]/', $name);
    }

    public static function validSubscription(mixed $subscription): bool
    {
        if (!is_array($subscription) || !is_string($subscription['endpoint'] ?? null)
            || strlen($subscription['endpoint']) > 2048 || !is_array($subscription['keys'] ?? null)) {
            return false;
        }
        if (!self::validEndpoint($subscription['endpoint'])) {
            return false;
        }

        return self::validKey($subscription['keys']['p256dh'] ?? null, 65)
            && self::validKey($subscription['keys']['auth'] ?? null, 16);
    }

    public static function validEndpoint(string $endpoint): bool
    {
        if (strlen($endpoint) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint)) {
            return false;
        }
        $url = parse_url($endpoint);
        if ($url === false || ($url['scheme'] ?? '') !== 'https'
            || isset($url['user']) || isset($url['pass']) || isset($url['port']) || isset($url['fragment'])) {
            return false;
        }
        $host = strtolower($url['host'] ?? '');
        if (!in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'], true)
            && !preg_match('/\A[a-z0-9-]+\.push\.apple\.com\z/', $host)
            && !preg_match('/\A[a-z0-9-]+\.notify\.windows\.com\z/', $host)) {
            return false;
        }

        return true;
    }

    private static function validKey(mixed $key, int $length): bool
    {
        if (!is_string($key) || !preg_match('/\A[A-Za-z0-9_-]+\z/', $key)) {
            return false;
        }
        $decoded = base64_decode(strtr($key, '-_', '+/'), true);

        return $decoded !== false && strlen($decoded) === $length
            && rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') === $key;
    }
}
