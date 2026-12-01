<?php

namespace App\Tests\Service;

use App\Controller\PushDeviceController;
use App\Controller\ManualPushController;
use App\Entity\PushDevice;
use App\Repository\PushDeviceRepository;
use App\Service\PushDeviceService;
use App\Service\ManualPushRateLimiter;
use App\Service\ManualPushTargets;
use App\Service\NotificationQueue;
use App\Service\WebPushSender;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\ManagerRegistry;
use DoctrineMigrations\Version20261202130000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__.'/../../migrations/Version20261202130000.php';

final class PushDeviceLifecycleTest extends KernelTestCase
{
    public function testRegistrationSynchronizationRevocationAndReactivation(): void
    {
        self::bootKernel();
        $existing = self::getContainer()->get('doctrine')->getManager();
        $params = $existing->getConnection()->getParams();
        unset($params['dbname'], $params['url']);
        $admin = DriverManager::getConnection($params);
        $database = 'push_lifecycle_test_'.bin2hex(random_bytes(6));
        $admin->createSchemaManager()->createDatabase($database);
        try {
            $params['dbname'] = $database;
            $connection = DriverManager::getConnection($params);
            $migration = new Version20261202130000($connection, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
            $manager = new EntityManager($connection, $existing->getConfiguration());
            $registry = $this->createMock(ManagerRegistry::class);
            $registry->method('getManagerForClass')->willReturn($manager);
            $repository = new PushDeviceRepository($registry);
            $service = new PushDeviceService($repository, $manager);
            $controller = new PushDeviceController($service, $repository, 'public', 'private', 'mailto:test@example.com', 'Europe/Paris');
            $controller->setContainer(new Container());
            $installation = str_repeat('a', 64);
            $credential = str_repeat('b', 64);
            $headers = ['HTTP_X_PUSH_INSTALLATION' => $installation, 'HTTP_X_PUSH_CREDENTIAL' => $credential];
            $subscription = [
                'endpoint' => 'https://fcm.googleapis.com/test',
                'keys' => ['p256dh' => self::key(65), 'auth' => self::key(16)],
            ];
            $request = fn (array $body, array $server = []) => Request::create('/api/push/device', 'POST', server: $server + $headers, content: json_encode($body, JSON_THROW_ON_ERROR));
            $payload = ['name' => 'Tablette', 'subscription' => $subscription, 'activate' => true];

            self::assertSame(200, $controller->register($request($payload))->getStatusCode());
            $targets = new ManualPushTargets($service, $repository);
            $limiter = $this->createMock(ManualPushRateLimiter::class);
            $limiter->method('reserve')->willReturnOnConsecutiveCalls('reservation', null);
            $sender = $this->createMock(WebPushSender::class);
            $sender->method('isConfigured')->willReturn(true);
            $manual = new ManualPushController($targets, $limiter, new NotificationQueue($connection), $sender, $connection, new NullLogger());
            $manual->setContainer(new Container());
            $manualRequest = fn (array $body, array $server = []) => Request::create('/api/push/send', 'POST', server: $server + $headers, content: json_encode($body, JSON_THROW_ON_ERROR));
            $message = ['title' => 'Test', 'message' => 'Message'];
            self::assertSame(409, $manual->send($manualRequest($message))->getStatusCode());
            self::assertSame(403, $manual->send($manualRequest($message, ['HTTP_X_PUSH_CREDENTIAL' => str_repeat('c', 64)]))->getStatusCode());
            self::assertSame(422, $manual->send($manualRequest([...$message, 'device' => 1]))->getStatusCode());
            self::assertSame(422, $manual->send($manualRequest([...$message, 'message' => str_repeat('x', 1025)]))->getStatusCode());
            $other = (new PushDevice())->setInstallationId(str_repeat('d', 64))
                ->setCredentialHash(hash('sha256', str_repeat('e', 64)))->setName('Téléphone')
                ->setEndpoint('https://fcm.googleapis.com/other')->setPublicKey(self::key(65).'other')
                ->setAuthToken(self::key(16))->setCreatedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->setUpdatedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            $manager->persist($other);
            $manager->flush();
            self::assertSame([$other], $targets->resolve($installation, $credential));
            self::assertNull($targets->resolve($installation, str_repeat('c', 64)));
            self::assertSame(202, $manual->send($manualRequest($message))->getStatusCode());
            self::assertSame((int) $other->getId(), (int) $connection->fetchOne('SELECT device_id FROM notification_delivery'));
            self::assertSame(429, $manual->send($manualRequest($message))->getStatusCode());
            $unconfigured = $this->createMock(WebPushSender::class);
            $unconfigured->method('isConfigured')->willReturn(false);
            $unusedLimiter = $this->createMock(ManualPushRateLimiter::class);
            $unusedLimiter->expects(self::never())->method('reserve');
            $unavailable = new ManualPushController($targets, $unusedLimiter, new NotificationQueue($connection), $unconfigured, $connection, new NullLogger());
            $unavailable->setContainer(new Container());
            self::assertSame(503, $unavailable->send($manualRequest($message))->getStatusCode());
            $failedQueue = $this->createMock(NotificationQueue::class);
            $failedQueue->method('enqueue')->willThrowException(new \RuntimeException('database unavailable'));
            $refundedLimiter = $this->createMock(ManualPushRateLimiter::class);
            $refundedLimiter->method('reserve')->willReturn('reservation');
            $refundedLimiter->expects(self::once())->method('release')->with('reservation');
            $failed = new ManualPushController($targets, $refundedLimiter, $failedQueue, $sender, $connection, new NullLogger());
            $failed->setContainer(new Container());
            self::assertSame(503, $failed->send($manualRequest($message))->getStatusCode());
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));
            $other->setActive(false);
            $manager->flush();
            self::assertSame([], $targets->resolve($installation, $credential));
            $manager->clear();
            $device = $service->authenticate($installation, $credential);
            self::assertInstanceOf(PushDevice::class, $device);
            self::assertTrue($device->isActive());
            self::assertNull($service->authenticate($installation, str_repeat('c', 64)));
            $current = $controller->current(Request::create('/api/push/device', 'GET', server: $headers));
            self::assertTrue($current->headers->hasCacheControlDirective('no-store'));
            self::assertSame(['id', 'name', 'active'], array_keys(json_decode($current->getContent(), true, flags: JSON_THROW_ON_ERROR)['device']));
            $subscription['endpoint'] = 'https://fcm.googleapis.com/new';
            $payload['subscription'] = $subscription;
            $payload['activate'] = false;
            self::assertSame(200, $controller->register($request($payload))->getStatusCode());
            $manager->clear();
            self::assertSame($subscription['endpoint'], $service->authenticate($installation, $credential)->getEndpoint());
            self::assertSame(200, $controller->remove(Request::create('/api/push/device', 'DELETE', server: $headers))->getStatusCode());
            self::assertSame(403, $manual->send($manualRequest($message))->getStatusCode());
            self::assertSame(403, $controller->register($request($payload))->getStatusCode());
            $payload['activate'] = true;
            self::assertSame(200, $controller->register($request($payload))->getStatusCode());
            $manager->clear();
            self::assertTrue($service->authenticate($installation, $credential)->isActive());
            self::assertSame(403, $controller->register($request($payload, ['HTTP_X_PUSH_CREDENTIAL' => str_repeat('c', 64)]))->getStatusCode());
            $payload['subscription']['endpoint'] = 'https://127.0.0.1/';
            self::assertSame(422, $controller->register($request($payload))->getStatusCode());
            $manager->close();
            $connection->close();
        } finally {
            $admin->createSchemaManager()->dropDatabase($database);
            $admin->close();
        }
    }

    private static function key(int $bytes): string
    {
        return rtrim(strtr(base64_encode(str_repeat('a', $bytes)), '+/', '-_'), '=');
    }
}
