<?php

namespace App\Tests\Service;

use App\Service\NotificationQueue;
use App\Service\ReminderManager;
use App\Service\ReminderProcessor;
use App\Service\ReminderSchedule;
use App\Controller\ReminderController;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261202130000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__.'/../../migrations/Version20261202130000.php';

final class ReminderProcessorTest extends KernelTestCase
{
    public function testRecoveryTargetsAndAtomicRollback(): void
    {
        self::bootKernel();
        $params = self::getContainer()->get('doctrine')->getConnection()->getParams();
        unset($params['dbname'], $params['url']);
        $admin = DriverManager::getConnection($params);
        $database = 'reminder_test_'.bin2hex(random_bytes(6));
        $admin->createSchemaManager()->createDatabase($database);
        try {
            $params['dbname'] = $database;
            $connection = DriverManager::getConnection($params);
            $migration = new Version20261202130000($connection, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
            $this->device($connection, 'a', true);
            $this->device($connection, 'b', false);
            $now = new \DateTimeImmutable('2026-07-10 12:00:00 UTC');
            $this->reminder($connection, 1, '2026-07-10 11:00:00');
            $this->reminder($connection, 2, '2026-07-09 12:00:00');
            $this->reminder($connection, 3, '2026-07-09 11:59:59');
            $this->reminder($connection, 4, '2026-07-08 12:00:00', '* * * * *');
            $this->reminder($connection, 5, '2026-07-10 11:30:00', '0 * * * *', false);
            $connection->insert('notification_reminder_target', ['notification_reminder_id' => 5, 'push_device_id' => 2]);
            $this->reminder($connection, 7, '2026-07-09 13:00:00', '0 * * * *');
            $connection->update('notification_reminder', ['ends_at' => '2026-07-10 11:30:00'], ['id' => 7]);
            $this->reminder($connection, 8, '2026-07-10 11:00:00', 'invalid');
            $this->reminder($connection, 9, '2026-07-01 11:00:00', '0 * * * *');
            $connection->update('notification_reminder', ['ends_at' => '2026-07-05 11:00:00'], ['id' => 9]);
            $this->reminder($connection, 10, '2026-07-10 11:45:00', null, false);
            $connection->insert('notification_reminder_target', ['notification_reminder_id' => 10, 'push_device_id' => 1]);
            $connection->insert('notification_reminder_target', ['notification_reminder_id' => 10, 'push_device_id' => 2]);
            $processor = new ReminderProcessor($connection, new NotificationQueue($connection), new ReminderSchedule('UTC'), new NullLogger());
            $processor->sweep($now);
            self::assertSame(5, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));
            self::assertSame(5, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_delivery'));
            self::assertSame('expired', $connection->fetchOne('SELECT status FROM notification_reminder WHERE id = 3'));
            self::assertSame('expired', $connection->fetchOne('SELECT status FROM notification_reminder WHERE id = 4'));
            self::assertSame('2026-07-10 12:01:00', $connection->fetchOne('SELECT next_due_at FROM notification_reminder WHERE id = 4'));
            self::assertSame('no_targets', $connection->fetchOne('SELECT status FROM notification_reminder WHERE id = 5'));
            self::assertSame('configuration_error', $connection->fetchOne('SELECT status FROM notification_reminder WHERE id = 8'));
            self::assertSame('expired', $connection->fetchOne('SELECT status FROM notification_reminder WHERE id = 9'));
            self::assertSame(0, (int) $connection->fetchOne('SELECT enabled FROM notification_reminder WHERE id = 7'));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence WHERE occurrence_key = ?', [hash('sha256', 'reminder:7:2026-07-10 11:00:00')]));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence WHERE occurrence_key = ?', [hash('sha256', 'reminder:4:2026-07-10 12:00:00')]));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_delivery d JOIN notification_occurrence o ON d.occurrence_id = o.id WHERE o.occurrence_key = ? AND d.device_id = 1', [hash('sha256', 'reminder:10:2026-07-10 11:45:00')]));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_delivery WHERE device_id = 2'));
            $processor->sweep($now);
            self::assertSame(5, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));

            $this->reminder($connection, 6, '2026-07-10 11:30:00');
            $queue = $this->createMock(NotificationQueue::class);
            $queue->method('enqueue')->willReturnCallback(static function (...$arguments) use ($connection): int {
                (new NotificationQueue($connection))->enqueue(...$arguments);
                throw new \RuntimeException('simulated failure');
            });
            $processor = new ReminderProcessor($connection, $queue, new ReminderSchedule('UTC'), new NullLogger());
            try {
                $processor->sweep($now);
                self::fail('Queue failure must propagate.');
            } catch (\RuntimeException $exception) {
                self::assertSame('simulated failure', $exception->getMessage());
            }
            self::assertSame('2026-07-10 11:30:00', $connection->fetchOne('SELECT next_due_at FROM notification_reminder WHERE id = 6'));
            self::assertSame(1, (int) $connection->fetchOne('SELECT enabled FROM notification_reminder WHERE id = 6'));
            self::assertSame(5, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));
            $otherConnection = DriverManager::getConnection($params);
            $otherConnection->executeStatement('SET innodb_lock_wait_timeout = 1');
            $otherProcessor = new ReminderProcessor($otherConnection, new NotificationQueue($otherConnection), new ReminderSchedule('UTC'), new NullLogger());
            $contended = false;
            $queue = $this->createMock(NotificationQueue::class);
            $queue->method('enqueue')->willReturnCallback(static function (...$arguments) use ($otherProcessor, $now, $connection, &$contended): int {
                try {
                    $otherProcessor->sweep($now);
                } catch (LockWaitTimeoutException) {
                    $contended = true;
                }
                return (new NotificationQueue($connection))->enqueue(...$arguments);
            });
            (new ReminderProcessor($connection, $queue, new ReminderSchedule('UTC'), new NullLogger()))->sweep($now);
            self::assertTrue($contended);
            $otherProcessor->sweep($now);
            self::assertSame(6, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));
            $otherConnection->close();

            $schedule = new ReminderSchedule('Europe/Paris');
            $controller = new ReminderController($connection, new ReminderManager($connection, $schedule), $schedule);
            $controller->setContainer(new Container());
            $start = $schedule->formatLocal((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+2 days'));
            $payload = ['title' => 'Created', 'message' => 'Message', 'targetAll' => false, 'targets' => [1],
                'enabled' => true, 'mode' => 'once', 'start' => $start, 'end' => ''];
            $request = static fn (string $method, array $data) => Request::create('/api/push/reminders', $method, content: json_encode($data, JSON_THROW_ON_ERROR));
            $preview = $request('POST', $payload);
            $preview->attributes->set('_route', 'api_push_reminders_preview');
            self::assertSame($start, json_decode($controller->save($preview)->getContent(), true)['next']);
            $created = $controller->save($request('POST', $payload));
            self::assertSame(201, $created->getStatusCode());
            $id = json_decode($created->getContent(), true)['id'];
            self::assertSame(1, (int) $connection->fetchOne('SELECT push_device_id FROM notification_reminder_target WHERE notification_reminder_id = ?', [$id]));
            $payload['targetAll'] = true;
            $payload['title'] = 'Updated';
            self::assertSame(200, $controller->save($request('PUT', $payload), $id)->getStatusCode());
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_reminder_target WHERE notification_reminder_id = ?', [$id]));
            self::assertSame('Updated', $connection->fetchOne('SELECT title FROM notification_reminder WHERE id = ?', [$id]));
            $invalidTarget = [...$payload, 'targetAll' => false, 'targets' => [9999]];
            self::assertSame(422, $controller->save($request('PUT', $invalidTarget), $id)->getStatusCode());
            self::assertSame('Updated', $connection->fetchOne('SELECT title FROM notification_reminder WHERE id = ?', [$id]));
            self::assertSame(200, $controller->enabled($id, $request('PATCH', ['enabled' => false]))->getStatusCode());
            self::assertSame(0, (int) $connection->fetchOne('SELECT enabled FROM notification_reminder WHERE id = ?', [$id]));
            self::assertSame(200, $controller->enabled($id, $request('PATCH', ['enabled' => true]))->getStatusCode());
            self::assertSame(200, $controller->delete($id)->getStatusCode());
            self::assertSame(404, $controller->delete($id)->getStatusCode());
            $connection->close();
        } finally {
            $admin->createSchemaManager()->dropDatabase($database);
            $admin->close();
        }
    }

    public function testGuidedValidationAndPreview(): void
    {
        $manager = new ReminderManager($this->createMock(Connection::class), new ReminderSchedule('Europe/Paris'));
        $now = new \DateTimeImmutable('2026-01-01 00:00 UTC');
        $data = [
            'title' => 'Title', 'message' => 'Message', 'targetAll' => true, 'targets' => [], 'enabled' => true,
            'mode' => 'guided', 'start' => '2026-01-01T10:00', 'end' => '2026-04-30T10:00',
            'guided' => ['frequency' => 'monthly', 'interval' => 1, 'hour' => 10, 'minute' => 0, 'day' => 31],
        ];
        $result = $manager->prepare($data, $now);
        self::assertSame('0 10 31 */1 *', $result['cron']);
        self::assertSame('2026-01-31 09:00', $result['next']->format('Y-m-d H:i'));
        $data['targetAll'] = false;
        $this->expectException(\InvalidArgumentException::class);
        $manager->prepare($data, $now);
    }

    public function testInvalidScheduleAndIntervalAreRejected(): void
    {
        $manager = new ReminderManager($this->createMock(Connection::class), new ReminderSchedule('Europe/Paris'));
        $now = new \DateTimeImmutable('2026-01-01 00:00 UTC');
        $data = ['title' => 'Title', 'message' => 'Message', 'targetAll' => true, 'targets' => [], 'enabled' => true,
            'mode' => 'guided', 'start' => '2026-01-01T10:00', 'end' => '',
            'guided' => ['frequency' => 'interval', 'interval' => 7]];
        foreach ([
            $data,
            [...$data, 'mode' => 'cron', 'cron' => 'invalid'],
            [...$data, 'mode' => 'once', 'start' => '2026-03-29T02:30'],
            [...$data, 'mode' => 'once', 'unexpected' => true],
        ] as $invalid) {
            try {
                $manager->prepare($invalid, $now);
                self::fail('Invalid reminder must be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function reminder(Connection $connection, int $id, string $due, ?string $cron = null, bool $all = true): void
    {
        $connection->insert('notification_reminder', [
            'id' => $id, 'title' => 'Title', 'message' => 'Message', 'enabled' => 1, 'target_all' => (int) $all,
            'next_due_at' => $due, 'cron_expression' => $cron, 'created_at' => $due, 'updated_at' => $due,
        ]);
    }

    private function device(Connection $connection, string $character, bool $active): void
    {
        $connection->insert('push_device', [
            'installation_id' => str_repeat($character, 64), 'credential_hash' => str_repeat($character, 64),
            'name' => 'Device', 'endpoint' => 'https://example.com', 'endpoint_hash' => str_repeat($character, 64),
            'public_key' => $character, 'auth_token' => $character, 'subscription_keys_hash' => str_repeat($character, 64),
            'content_encoding' => 'aes128gcm', 'active' => (int) $active,
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
    }
}
