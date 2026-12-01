<?php

namespace App\Tests\Repository;

use App\Entity\NotificationDelivery;
use App\Entity\NotificationOccurrence;
use App\Entity\NotificationReminder;
use App\Entity\NotificationRule;
use App\Entity\PushDevice;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use DoctrineMigrations\Version20261202130000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

require_once __DIR__.'/../../migrations/Version20261202130000.php';

final class NotificationSchemaTest extends KernelTestCase
{
    public function testMigrationMatchesMappingAndProtectsTargetsAndDeliveries(): void
    {
        self::bootKernel();
        $existing = self::getContainer()->get('doctrine')->getManager();
        $params = $existing->getConnection()->getParams();
        unset($params['dbname'], $params['url']);
        $admin = DriverManager::getConnection($params);
        $database = 'notification_test_'.bin2hex(random_bytes(6));
        $admin->createSchemaManager()->createDatabase($database);

        try {
            $params['dbname'] = $database;
            $connection = DriverManager::getConnection($params);
            $migration = new Version20261202130000($connection, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
            $upStatementCount = count($migration->getSql());

            $manager = new EntityManager($connection, $existing->getConfiguration());
            $metadata = array_map($manager->getClassMetadata(...), [
                PushDevice::class, NotificationReminder::class, NotificationRule::class,
                NotificationOccurrence::class, NotificationDelivery::class,
            ]);
            self::assertSame([], (new SchemaTool($manager))->getUpdateSchemaSql($metadata));

            $now = new \DateTimeImmutable('2026-01-01 12:00:00', new \DateTimeZone('UTC'));
            $device = (new PushDevice())
                ->setInstallationId('installation-1')->setCredentialHash(str_repeat('a', 64))
                ->setName('Tablet')->setEndpoint('https://push.example/one')
                ->setPublicKey('key-1')->setAuthToken('auth-1')
                ->setCreatedAt($now)->setUpdatedAt($now);
            $reminder = (new NotificationReminder())
                ->setTitle('Reminder')->setMessage('Message')->setTargetAll(false)
                ->setCreatedAt($now)->setUpdatedAt($now)->addTarget($device);
            $occurrence = (new NotificationOccurrence())
                ->setOccurrenceKey(str_repeat('b', 64))->setSourceType('manual')
                ->setTitle('Title')->setMessage('Message')->setCreatedAt($now);
            $delivery = (new NotificationDelivery())
                ->setDevice($device)->setOccurrence($occurrence)->setAvailableAt($now);
            foreach ([$device, $reminder, $occurrence, $delivery] as $entity) {
                $manager->persist($entity);
            }
            $manager->flush();
            $manager->clear();

            $stored = $manager->find(NotificationReminder::class, $reminder->getId());
            self::assertFalse($stored->isTargetAll());
            self::assertCount(1, $stored->getTargets());

            try {
                $connection->executeStatement('DELETE FROM push_device WHERE id = ?', [$device->getId()]);
                self::fail('A selected device must not be deleted.');
            } catch (ForeignKeyConstraintViolationException) {
                self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM push_device'));
            }

            try {
                $connection->executeStatement(
                    'INSERT INTO notification_delivery (occurrence_id, device_id, status, attempts, available_at) VALUES (?, ?, ?, 0, ?)',
                    [$occurrence->getId(), $device->getId(), 'pending', '2026-01-01 12:00:00']
                );
                self::fail('A delivery must be unique per occurrence and device.');
            } catch (UniqueConstraintViolationException) {
                self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_delivery'));
            }

            foreach ([
                ['installation-1', 'https://push.example/two', 'key-2', 'auth-2'],
                ['installation-2', 'https://push.example/one', 'key-2', 'auth-2'],
                ['installation-2', 'https://push.example/two', 'key-1', 'auth-1'],
            ] as [$installation, $endpoint, $key, $auth]) {
                try {
                    $connection->executeStatement(
                        'INSERT INTO push_device (installation_id, credential_hash, name, endpoint, endpoint_hash, public_key, auth_token, subscription_keys_hash, content_encoding, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)',
                        [$installation, str_repeat('c', 64), 'Other', $endpoint, hash('sha256', $endpoint), $key, $auth, hash('sha256', json_encode([$key, $auth], JSON_THROW_ON_ERROR)), 'aes128gcm', '2026-01-01 12:00:00', '2026-01-01 12:00:00']
                    );
                    self::fail('Duplicate installation or subscription must be rejected.');
                } catch (UniqueConstraintViolationException) {
                    self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM push_device'));
                }
            }

            $migration->down(new Schema());
            foreach (array_slice($migration->getSql(), $upStatementCount) as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
            self::assertSame([], $connection->createSchemaManager()->listTableNames());
            $connection->close();
        } finally {
            $admin->createSchemaManager()->dropDatabase($database);
            $admin->close();
        }
    }

    public function testSubscriptionHashesFollowChanges(): void
    {
        $device = (new PushDevice())->setEndpoint('https://push.example/one')
            ->setAuthToken('auth')->setPublicKey('key');
        self::assertSame(hash('sha256', 'https://push.example/one'), $device->getEndpointHash());
        $first = $device->getSubscriptionKeysHash();
        $device->setPublicKey('other');
        self::assertNotSame($first, $device->getSubscriptionKeysHash());
        $device->setEndpoint('https://push.example/two');
        self::assertSame(hash('sha256', 'https://push.example/two'), $device->getEndpointHash());
    }
}
