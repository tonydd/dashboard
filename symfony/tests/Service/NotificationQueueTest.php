<?php

namespace App\Tests\Service;

use App\Entity\PushDevice;
use App\Message\DeliverNotification;
use App\Repository\PushDeviceRepository;
use App\Scheduler\Handler\NotificationSweepHandler;
use App\Scheduler\Message\NotificationSweepMessage;
use App\Service\ManualPushTargets;
use App\Service\NotificationDeliveryProcessor;
use App\Service\NotificationQueue;
use App\Service\PushDeviceService;
use App\Service\WebPushSender;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\ManagerRegistry;
use DoctrineMigrations\Version20261202130000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

require_once __DIR__.'/../../migrations/Version20261202130000.php';

final class NotificationQueueTest extends KernelTestCase
{
    public function testAtomicQueueRecoveryAndPurge(): void
    {
        self::bootKernel();
        $existing = self::getContainer()->get('doctrine')->getManager();
        $params = $existing->getConnection()->getParams();
        unset($params['dbname'], $params['url']);
        $admin = DriverManager::getConnection($params);
        $database = 'notification_queue_test_'.bin2hex(random_bytes(6));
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
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $device = (new PushDevice())->setInstallationId(str_repeat('a', 64))
                ->setCredentialHash(hash('sha256', str_repeat('b', 64)))->setName('Tablet')
                ->setEndpoint('https://fcm.googleapis.com/test')->setPublicKey('key')->setAuthToken('auth')
                ->setCreatedAt($now)->setUpdatedAt($now);
            $other = (new PushDevice())->setInstallationId(str_repeat('c', 64))
                ->setCredentialHash(str_repeat('d', 64))->setName('Phone')
                ->setEndpoint('https://fcm.googleapis.com/other')->setPublicKey('other')->setAuthToken('auth')
                ->setCreatedAt($now)->setUpdatedAt($now);
            $manager->persist($device);
            $manager->persist($other);
            $manager->flush();
            $queue = new NotificationQueue($connection);
            $registry = $this->createMock(ManagerRegistry::class);
            $registry->method('getManagerForClass')->willReturn($manager);
            $repository = new PushDeviceRepository($registry);
            $targets = new ManualPushTargets(new PushDeviceService($repository, $manager), $repository);

            try {
                $queue->enqueue(str_repeat('a', 64), 'manual', 'Title', 'Message', [$device->getId()]);
                self::fail('A transaction is required.');
            } catch (\LogicException) {
                self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));
            }
            $connection->beginTransaction();
            self::assertNull($targets->resolveLocked($connection, str_repeat('a', 64), str_repeat('c', 64)));
            self::assertSame([$other->getId()], $targets->resolveLocked($connection, str_repeat('a', 64), str_repeat('b', 64)));
            $queue->enqueue(str_repeat('a', 64), 'manual', 'Title', 'Message', [$other->getId(), $other->getId()]);
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_delivery'));
            $connection->rollBack();
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));
            $connection->beginTransaction();
            $queue->enqueue(str_repeat('b', 64), 'manual', 'Title', 'Message', [$device->getId()]);
            $connection->commit();
            $id = (int) $connection->fetchOne('SELECT id FROM notification_delivery');
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use ($id): Envelope {
                self::assertInstanceOf(DeliverNotification::class, $message);
                self::assertSame($id, $message->deliveryId);

                return new Envelope($message);
            });
            $sweep = new NotificationSweepHandler($connection, $bus);
            $sweep(new NotificationSweepMessage());
            $sender = $this->createMock(WebPushSender::class);
            $sender->expects(self::exactly(2))->method('send')->willReturnOnConsecutiveCalls('temporary', 'expired');
            $processor = new NotificationDeliveryProcessor($connection, $manager, $sender, new NullLogger());
            $processor->process($id);
            self::assertSame('pending', $connection->fetchOne('SELECT status FROM notification_delivery WHERE id = ?', [$id]));
            self::assertSame(1, (int) $connection->fetchOne('SELECT attempts FROM notification_delivery WHERE id = ?', [$id]));
            $processor->process($id);
            $connection->executeStatement("UPDATE notification_delivery SET available_at = '2020-01-01 00:00:00' WHERE id = ?", [$id]);
            $processor->process($id);
            self::assertSame('expired', $connection->fetchOne('SELECT status FROM notification_delivery WHERE id = ?', [$id]));
            self::assertSame(0, (int) $connection->fetchOne('SELECT active FROM push_device WHERE id = ?', [$device->getId()]));
            $connection->executeStatement("UPDATE notification_delivery SET finished_at = '2020-01-01 00:00:00' WHERE id = ?", [$id]);
            $connection->executeStatement("UPDATE notification_occurrence SET created_at = '2020-01-01 00:00:00'");
            $sweep(new NotificationSweepMessage());
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_delivery'));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));

            $connection->beginTransaction();
            $queue->enqueue(str_repeat('c', 64), 'manual', 'Title', 'Message', [$other->getId()]);
            $connection->commit();
            $id = (int) $connection->fetchOne('SELECT id FROM notification_delivery');
            $connection->executeStatement("UPDATE notification_delivery SET status = 'processing', attempts = 1, claim_token = 'old', claimed_until = '2020-01-01 00:00:00' WHERE id = ?", [$id]);
            $sender = $this->createMock(WebPushSender::class);
            $processor = new NotificationDeliveryProcessor($connection, $manager, $sender, new NullLogger());
            $sender->expects(self::once())->method('send')->willReturnCallback(function () use ($processor, $id, $connection, $other): string {
                $processor->process($id);
                $connection->executeStatement('UPDATE push_device SET endpoint_hash = ? WHERE id = ?', [str_repeat('e', 64), $other->getId()]);

                return 'expired';
            });
            $processor->process($id);
            self::assertSame(2, (int) $connection->fetchOne('SELECT attempts FROM notification_delivery WHERE id = ?', [$id]));
            self::assertSame(1, (int) $connection->fetchOne('SELECT active FROM push_device WHERE id = ?', [$other->getId()]));
            self::assertSame('expired', $connection->fetchOne('SELECT status FROM notification_delivery WHERE id = ?', [$id]));

            $connection->executeStatement("UPDATE notification_delivery SET status = 'processing', attempts = 3, claim_token = 'old', claimed_until = '2020-01-01 00:00:00' WHERE id = ?", [$id]);
            $sweep(new NotificationSweepMessage());
            self::assertSame('failed', $connection->fetchOne('SELECT status FROM notification_delivery WHERE id = ?', [$id]));
            self::assertSame('attempts_exhausted', $connection->fetchOne('SELECT error_code FROM notification_delivery WHERE id = ?', [$id]));

            $connection->beginTransaction();
            $queue->enqueue(str_repeat('d', 64), 'manual', 'Title', 'Message', [$other->getId()]);
            $connection->commit();
            $id = (int) $connection->fetchOne('SELECT MAX(id) FROM notification_delivery');
            $sender = $this->createMock(WebPushSender::class);
            $sender->expects(self::once())->method('send')->willReturn('accepted');
            $processor = new NotificationDeliveryProcessor($connection, $manager, $sender, new NullLogger());
            $processor->process($id);
            $processor->process($id);
            self::assertSame('accepted', $connection->fetchOne('SELECT status FROM notification_delivery WHERE id = ?', [$id]));
            self::assertNull($connection->fetchOne('SELECT claim_token FROM notification_delivery WHERE id = ?', [$id]));

            $connection->beginTransaction();
            $queue->enqueue(str_repeat('e', 64), 'manual', 'Title', 'Message', [$other->getId()]);
            $connection->commit();
            $id = (int) $connection->fetchOne('SELECT MAX(id) FROM notification_delivery');
            $connection->executeStatement('UPDATE push_device SET active = 0 WHERE id = ?', [$other->getId()]);
            $processor->process($id);
            self::assertSame('inactive', $connection->fetchOne('SELECT status FROM notification_delivery WHERE id = ?', [$id]));
            $manager->close();
            $connection->close();
        } finally {
            $admin->createSchemaManager()->dropDatabase($database);
            $admin->close();
        }
    }
}
