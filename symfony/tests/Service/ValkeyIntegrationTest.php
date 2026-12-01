<?php

namespace App\Tests\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

final class ValkeyIntegrationTest extends TestCase
{
    public function testCacheAndSessionHandlerRoundTripDataThroughValkey(): void
    {
        $redis = RedisAdapter::createConnection($this->valkeyUrl());
        $namespace = 'phpunit_'.bin2hex(random_bytes(8));
        $cache = new RedisAdapter($redis, $namespace, 60);
        $key = 'cache-entry';
        $sessionId = bin2hex(random_bytes(16));
        $sessionHandler = new RedisSessionHandler($redis, [
            'prefix' => $namespace.'_session_',
            'ttl' => 60,
        ]);

        try {
            $item = $cache->getItem($key);
            $item->set('cached-value');

            self::assertTrue($cache->save($item));
            self::assertSame('cached-value', $cache->getItem($key)->get());

            self::assertTrue($sessionHandler->open('', 'PHPSESSID'));
            self::assertTrue($sessionHandler->write($sessionId, 'session-value'));
            self::assertSame('session-value', $sessionHandler->read($sessionId));
        } finally {
            $cache->deleteItem($key);
            $sessionHandler->destroy($sessionId);
            $sessionHandler->close();
        }
    }

    public function testMessengerTransportRoundTripsMessageThroughIsolatedStream(): void
    {
        $valkeyUrl = $this->valkeyUrl();
        $stream = 'phpunit_'.bin2hex(random_bytes(8));
        $transport = (new RedisTransportFactory())->createTransport(
            $valkeyUrl,
            [
                'stream' => $stream,
                'group' => 'phpunit',
                'consumer' => 'phpunit',
            ],
            new PhpSerializer(),
        );
        $payload = bin2hex(random_bytes(8));

        try {
            $transport->setup();
            $transport->send(new Envelope((object) ['payload' => $payload]));

            $received = [];
            foreach ($transport->get() as $envelope) {
                $received[] = $envelope;
            }

            self::assertCount(1, $received);
            self::assertSame($payload, $received[0]->getMessage()->payload);
            $transport->ack($received[0]);
        } finally {
            if ($transport instanceof CloseableTransportInterface) {
                $transport->close();
            }

            $redis = RedisAdapter::createConnection($valkeyUrl);
            $redis->del($stream);
            $redis->del($stream.'__queue');
        }
    }

    private function valkeyUrl(): string
    {
        $url = $_SERVER['VALKEY_URL'] ?? $_ENV['VALKEY_URL'] ?? getenv('VALKEY_URL');

        return is_string($url) && '' !== $url ? $url : 'redis://127.0.0.1:6379';
    }
}
