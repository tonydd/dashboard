<?php

namespace App\Tests\Service;

use App\Controller\NotificationRuleController;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\LocalTransportService;
use App\Service\NotificationQueue;
use App\Service\NotificationRuleEvaluator;
use App\Service\NotificationRuleManager;
use App\Service\NotificationRuleProcessor;
use App\Service\NotificationSources;
use App\Service\WasteCollectionService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261202130000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__.'/../../migrations/Version20261202130000.php';

final class NotificationRuleProcessorTest extends KernelTestCase
{
    public function testRulesAreAtomicAndUnavailableValuesDoNotRearm(): void
    {
        self::bootKernel();
        $params = self::getContainer()->get('doctrine')->getConnection()->getParams();
        unset($params['dbname'], $params['url']);
        $admin = DriverManager::getConnection($params);
        $database = 'notification_rule_test_'.bin2hex(random_bytes(6));
        $admin->createSchemaManager()->createDatabase($database);
        try {
            $params['dbname'] = $database;
            $connection = DriverManager::getConnection($params);
            $migration = new Version20261202130000($connection, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
            $this->device($connection);
            $now = new \DateTimeImmutable('2026-07-10 12:00:00 UTC');
            $value = -1;
            $updated = $now;
            $repository = $this->createMock(KeyValueRepository::class);
            $repository->method('getValue')->willReturnCallback(static function (KeyValueKey $key) use (&$value) {
                return $key === KeyValueKey::Solar ? ['production' => $value] : null;
            });
            $repository->method('getUpdatedAt')->willReturnCallback(static function (KeyValueKey $key) use (&$updated) {
                return $key === KeyValueKey::Solar ? $updated : null;
            });
            $repository->method('getSnapshot')->willReturnCallback(static function (KeyValueKey $key) use (&$value, &$updated) {
                return ['value' => $key === KeyValueKey::Solar ? ['production' => $value] : null, 'updatedAt' => $key === KeyValueKey::Solar ? $updated : null];
            });
            $sources = new NotificationSources($repository, new LocalTransportService(new MockHttpClient(), $repository), new WasteCollectionService($repository, new NullLogger()));
            $manager = new NotificationRuleManager($connection, $sources);
            $controller = new NotificationRuleController($connection, $manager, $sources);
            $controller->setContainer(new Container());
            $payload = ['name' => 'Solar', 'title' => 'Low', 'message' => 'Low production', 'source' => 'solar',
                'condition' => ['operator' => 'lt', 'threshold' => 0], 'repeatIntervalSeconds' => 600,
                'enabled' => true, 'targetAll' => false, 'targets' => [1]];
            $request = static fn (string $method, array $data) => Request::create('/api/push/rules', $method, content: json_encode($data, JSON_THROW_ON_ERROR));
            $created = $controller->save($request('POST', $payload));
            self::assertSame(201, $created->getStatusCode());
            $id = json_decode($created->getContent(), true, 16, JSON_THROW_ON_ERROR)['id'];
            $processor = new NotificationRuleProcessor($connection, $sources, new NotificationRuleEvaluator(), new NotificationQueue($connection), new NullLogger());

            $processor->sweep($now);
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));
            self::assertNull($connection->fetchOne('SELECT previous_match FROM notification_rule WHERE id = ?', [$id]));
            $connection->update('push_device', ['active' => 1], ['id' => 1]);
            $processor->sweep($now);
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_delivery'));
            $processor->sweep($now);
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));

            $value = 1;
            $processor->sweep($now->modify('+6 minutes'));
            self::assertSame(1, (int) $connection->fetchOne('SELECT previous_match FROM notification_rule WHERE id = ?', [$id]));
            $updated = $now->modify('+6 minutes');
            $processor->sweep($updated);
            self::assertSame(0, (int) $connection->fetchOne('SELECT previous_match FROM notification_rule WHERE id = ?', [$id]));
            $value = -1;
            $processor->sweep($updated);
            self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));
            $updated = $now->modify('+16 minutes');
            $processor->sweep($updated);
            self::assertSame(3, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));

            $controller->enabled($id, $request('PATCH', ['enabled' => false]));
            $controller->enabled($id, $request('PATCH', ['enabled' => true]));
            self::assertNull($connection->fetchOne('SELECT previous_match FROM notification_rule WHERE id = ?', [$id]));
            $queue = $this->createMock(NotificationQueue::class);
            $queue->method('enqueue')->willReturnCallback(static function (...$arguments) use ($connection): int {
                (new NotificationQueue($connection))->enqueue(...$arguments);
                throw new \RuntimeException('simulated failure');
            });
            try {
                (new NotificationRuleProcessor($connection, $sources, new NotificationRuleEvaluator(), $queue, new NullLogger()))->sweep($updated);
                self::fail('Queue failure must roll back.');
            } catch (\RuntimeException $exception) {
                self::assertSame('simulated failure', $exception->getMessage());
            }
            self::assertSame(3, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));
            self::assertNull($connection->fetchOne('SELECT previous_match FROM notification_rule WHERE id = ?', [$id]));
            $other = DriverManager::getConnection($params);
            $other->executeStatement('SET innodb_lock_wait_timeout = 1');
            $otherProcessor = new NotificationRuleProcessor($other, $sources, new NotificationRuleEvaluator(), new NotificationQueue($other), new NullLogger());
            $contended = false;
            $queue = $this->createMock(NotificationQueue::class);
            $queue->method('enqueue')->willReturnCallback(static function (...$arguments) use ($connection, $otherProcessor, $updated, &$contended): int {
                try {
                    $otherProcessor->sweep($updated);
                } catch (LockWaitTimeoutException) {
                    $contended = true;
                }
                return (new NotificationQueue($connection))->enqueue(...$arguments);
            });
            (new NotificationRuleProcessor($connection, $sources, new NotificationRuleEvaluator(), $queue, new NullLogger()))->sweep($updated);
            self::assertTrue($contended);
            $otherProcessor->sweep($updated);
            $other->close();
            self::assertSame(4, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification_occurrence'));
            $listed = json_decode($controller->list()->getContent(), true, 16, JSON_THROW_ON_ERROR);
            self::assertSame([1], $listed['rules'][0]['targets']);
            self::assertSame(1, $listed['rules'][0]['activeTargets']);
            self::assertSame('solar', $listed['rules'][0]['source']);
            $invalid = [...$payload, 'targets' => [999]];
            self::assertSame(422, $controller->save($request('PUT', $invalid), $id)->getStatusCode());
            $payload['title'] = 'Changed';
            self::assertSame(200, $controller->save($request('PUT', $payload), $id)->getStatusCode());
            self::assertSame(1, (int) $connection->fetchOne('SELECT previous_match FROM notification_rule WHERE id = ?', [$id]));
            $payload['condition']['threshold'] = -5;
            self::assertSame(200, $controller->save($request('PUT', $payload), $id)->getStatusCode());
            self::assertNull($connection->fetchOne('SELECT previous_match FROM notification_rule WHERE id = ?', [$id]));
            self::assertSame(200, $controller->delete($id)->getStatusCode());
            self::assertSame(404, $controller->delete($id)->getStatusCode());
            $connection->close();
        } finally {
            $admin->createSchemaManager()->dropDatabase($database);
            $admin->close();
        }
    }

    public function testConditionValidationRejectsInvalidInputs(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $sources = new NotificationSources($repository, new LocalTransportService(new MockHttpClient(), $repository), new WasteCollectionService($repository, new NullLogger()));
        $manager = new NotificationRuleManager($this->createMock(Connection::class), $sources);
        $valid = ['name' => 'Train', 'title' => 'Title', 'message' => 'Message', 'source' => 'train_cancelled',
            'condition' => ['operator' => 'eq', 'threshold' => true], 'repeatIntervalSeconds' => null,
            'enabled' => true, 'targetAll' => true, 'targets' => []];
        self::assertTrue($manager->prepare($valid)['condition']['threshold']);
        foreach ([
            [...$valid, 'source' => 'unknown'],
            [...$valid, 'condition' => ['operator' => 'lt', 'threshold' => true]],
            [...$valid, 'condition' => ['operator' => 'eq', 'threshold' => 1]],
            [...$valid, 'repeatIntervalSeconds' => 59],
            [...$valid, 'targetAll' => false],
            [...$valid, 'extra' => true],
        ] as $invalid) {
            try {
                $manager->prepare($invalid);
                self::fail('Invalid rule must be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function device(Connection $connection): void
    {
        $connection->insert('push_device', [
            'installation_id' => str_repeat('a', 64), 'credential_hash' => str_repeat('a', 64),
            'name' => 'Device', 'endpoint' => 'https://example.com', 'endpoint_hash' => str_repeat('a', 64),
            'public_key' => 'a', 'auth_token' => 'a', 'subscription_keys_hash' => str_repeat('a', 64),
            'content_encoding' => 'aes128gcm', 'active' => 0,
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
    }
}
