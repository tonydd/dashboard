<?php

namespace App\Tests\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\TrustedDeviceService;
use PHPUnit\Framework\TestCase;

final class TrustedDeviceServiceTest extends TestCase
{
    public function testRegisterAndAuthenticateToken(): void
    {
        $stored = null;
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')
            ->with(KeyValueKey::TrustedDevices)
            ->willReturnCallback(static function () use (&$stored) {
                return $stored;
            });
        $repository->method('setValue')
            ->with(KeyValueKey::TrustedDevices, self::isType('array'))
            ->willReturnCallback(static function (KeyValueKey $key, mixed $value) use (&$stored): void {
                $stored = $value;
            });

        $service = new TrustedDeviceService($repository);

        $registered = $service->register('tablet', 'Tablette cuisine', 'Mozilla/5.0');
        self::assertNotEmpty($registered['token']);
        self::assertSame('Tablette cuisine', $registered['device']['name']);
        self::assertSame('tablet', $registered['device']['username']);
        self::assertNotSame($registered['token'], $registered['device']['tokenHash']);

        $authenticated = $service->authenticateToken($registered['token']);
        self::assertNotNull($authenticated);
        self::assertSame($registered['device']['id'], $authenticated['id']);

        self::assertNull($service->authenticateToken('wrong-token'));
        self::assertNull($service->authenticateToken(''));
    }

    public function testRevokeAndRevokeByToken(): void
    {
        $stored = null;
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')
            ->with(KeyValueKey::TrustedDevices)
            ->willReturnCallback(static function () use (&$stored) {
                return $stored;
            });
        $repository->method('setValue')
            ->with(KeyValueKey::TrustedDevices, self::isType('array'))
            ->willReturnCallback(static function (KeyValueKey $key, mixed $value) use (&$stored): void {
                $stored = $value;
            });

        $service = new TrustedDeviceService($repository);

        $first = $service->register('tablet', 'Tablette 1');
        $second = $service->register('tablet', 'Tablette 2');
        self::assertCount(2, $service->list());

        self::assertTrue($service->revoke($first['device']['id']));
        self::assertFalse($service->revoke('non-existent'));
        self::assertNull($service->authenticateToken($first['token']));
        self::assertNotNull($service->authenticateToken($second['token']));

        self::assertTrue($service->revokeByToken($second['token']));
        self::assertFalse($service->revokeByToken($second['token']));
        self::assertSame([], $service->list());
    }

    public function testListIgnoresMalformedEntries(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')
            ->with(KeyValueKey::TrustedDevices)
            ->willReturn([
                'not-an-array',
                ['id' => '', 'name' => 'bad'],
                [
                    'id' => 'abc123',
                    'name' => 'Cuisine',
                    'username' => 'tablet',
                    'tokenHash' => 'hash',
                    'createdAt' => '2026-11-30T09:00:00+00:00',
                ],
            ]);

        $service = new TrustedDeviceService($repository);
        $devices = $service->list();

        self::assertCount(1, $devices);
        self::assertSame('abc123', $devices[0]['id']);
    }
}
