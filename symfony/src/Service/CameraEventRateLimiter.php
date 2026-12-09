<?php

namespace App\Service;

/**
 * Sliding-window limiter for camera motion events, one window per camera.
 *
 * Same Lua script and window as ManualPushRateLimiter (10 events / 60 s), but the
 * key is passed per call: the caller scopes it to the publishing camera so one
 * noisy camera cannot silence another one.
 */
class CameraEventRateLimiter
{
    private const PREFIX = 'dashboard:camera:events:';
    private const LIMIT = 10;
    private const WINDOW_SECONDS = 60;

    public function __construct(
        private readonly \Redis $redis,
    ) {
    }

    public function reserve(string $camera): bool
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
            LUA, [$this->key($camera), $token], 1);
        if (!is_int($count)) {
            throw new \RuntimeException('Unable to enforce the camera event rate limit.');
        }

        return $count === 1;
    }

    public function key(string $camera): string
    {
        return self::PREFIX.hash('sha1', $camera).':rate:v1';
    }

    /** @return array{limit: int, windowSeconds: int} */
    public function policy(): array
    {
        return ['limit' => self::LIMIT, 'windowSeconds' => self::WINDOW_SECONDS];
    }
}
