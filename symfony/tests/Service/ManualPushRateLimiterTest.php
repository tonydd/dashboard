<?php

namespace App\Tests\Service;

use App\Service\ManualPushRateLimiter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;

final class ManualPushRateLimiterTest extends KernelTestCase
{
    public function testLimitIsSharedAndExpires(): void
    {
        self::bootKernel();
        $redis = RedisAdapter::createConnection(self::getContainer()->getParameter('valkeyUrl'));
        $key = 'dashboard:push:test:'.bin2hex(random_bytes(12));
        $first = new ManualPushRateLimiter($redis, $key);
        $second = new ManualPushRateLimiter($redis, $key);
        try {
            for ($i = 0; $i < 10; ++$i) {
                $token = ($i % 2 === 0 ? $first : $second)->reserve();
                self::assertNotNull($token);
            }
            self::assertNull($second->reserve());
            $first->release($token);
            self::assertNotNull($second->reserve());
            self::assertNull($first->reserve());
            self::assertGreaterThan(0, $redis->ttl($key));
            self::assertLessThanOrEqual(60, $redis->ttl($key));
        } finally {
            $redis->del($key);
        }
    }
}
