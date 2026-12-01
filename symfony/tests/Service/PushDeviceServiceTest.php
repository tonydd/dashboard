<?php

namespace App\Tests\Service;

use App\Entity\PushDevice;
use App\Repository\PushDeviceRepository;
use App\Service\PushDeviceService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class PushDeviceServiceTest extends TestCase
{
    public function testValidatesPushProvidersAndKeys(): void
    {
        $valid = [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc',
            'keys' => ['p256dh' => self::key(65), 'auth' => self::key(16)],
        ];
        self::assertTrue(PushDeviceService::validSubscription($valid));
        foreach ([
            'http://fcm.googleapis.com/test',
            'https://fcm.googleapis.com@127.0.0.1/test',
            'https://fcm.googleapis.com.evil.example/test',
            'https://fcm.googleapis.com:443/test',
            'https://127.0.0.1/test',
            "https://fcm.googleapis.com/\npath",
            'https://fcm.googleapis.com\@127.0.0.1/test',
        ] as $endpoint) {
            self::assertFalse(PushDeviceService::validSubscription([...$valid, 'endpoint' => $endpoint]));
        }
        self::assertTrue(PushDeviceService::validSubscription([...$valid, 'endpoint' => 'https://web.push.apple.com/test']));
        self::assertTrue(PushDeviceService::validSubscription([...$valid, 'endpoint' => 'https://updates.push.services.mozilla.com/test']));
        self::assertFalse(PushDeviceService::validSubscription([...$valid, 'keys' => ['p256dh' => self::key(64), 'auth' => self::key(16)]]));
        self::assertFalse(PushDeviceService::validSubscription([...$valid, 'keys' => ['p256dh' => self::key(65), 'auth' => 'invalid']]));
        self::assertFalse(PushDeviceService::validName("Nom\ninvalide"));
        self::assertFalse(PushDeviceService::validName(str_repeat('a', 121)));
    }

    public function testOnlyLocalCredentialAuthenticatesDevice(): void
    {
        $installation = str_repeat('a', 64);
        $credential = str_repeat('b', 64);
        $device = (new PushDevice())->setInstallationId($installation)->setCredentialHash(hash('sha256', $credential));
        $repository = $this->createMock(PushDeviceRepository::class);
        $repository->method('findOneBy')->willReturn($device);
        $service = new PushDeviceService($repository, $this->createMock(EntityManagerInterface::class));

        self::assertSame($device, $service->authenticate($installation, $credential));
        self::assertNull($service->authenticate($installation, str_repeat('c', 64)));
        self::assertNull($service->authenticate('invalid', $credential));
    }

    public function testExplicitReactivationAndRevocationPreserveDevice(): void
    {
        $installation = str_repeat('a', 64);
        $credential = str_repeat('b', 64);
        $device = (new PushDevice())->setInstallationId($installation)
            ->setCredentialHash(hash('sha256', $credential))->setActive(false);
        $repository = $this->createMock(PushDeviceRepository::class);
        $repository->method('findOneBy')->willReturn($device);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::exactly(3))->method('flush');
        $service = new PushDeviceService($repository, $manager);
        $subscription = ['endpoint' => 'https://fcm.googleapis.com/test', 'keys' => ['p256dh' => self::key(65), 'auth' => self::key(16)]];

        $service->register($installation, $credential, 'Tablette', $subscription, false);
        self::assertFalse($device->isActive());
        $service->register($installation, $credential, 'Tablette', $subscription, true);
        self::assertTrue($device->isActive());
        $service->revoke($device);
        self::assertFalse($device->isActive());
    }

    private static function key(int $bytes): string
    {
        return rtrim(strtr(base64_encode(str_repeat('a', $bytes)), '+/', '-_'), '=');
    }
}
