<?php

namespace App\Service;

class ManualPushRateLimiter
{
    public function __construct(
        private readonly \Redis $redis,
        private readonly string $key = 'dashboard:push:manual:rate:v2',
    ) {
    }

    public function reserve(): ?string
    {
        $token = bin2hex(random_bytes(16));
        $count = $this->redis->eval(<<<'LUA'
            local now = redis.call('TIME')[1]
            redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now - 60)
            if redis.call('ZCARD', KEYS[1]) >= 10 then
                return 0
            end
            redis.call('ZADD', KEYS[1], now, ARGV[1])
            redis.call('EXPIRE', KEYS[1], 60)
            return 1
            LUA, [$this->key, $token], 1);
        if (!is_int($count)) {
            throw new \RuntimeException('Unable to enforce the notification rate limit.');
        }

        return $count === 1 ? $token : null;
    }

    public function release(string $token): void
    {
        if ($this->redis->zRem($this->key, $token) === false) {
            throw new \RuntimeException('Unable to release the notification rate limit.');
        }
    }
}
