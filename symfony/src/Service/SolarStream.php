<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

/**
 * SSE loop for the solar endpoint (/api/solar/stream); see
 * AbstractKeyValueStream for the shared behaviour.
 */
final class SolarStream extends AbstractKeyValueStream
{
    public function __construct(
        KeyValueRepository $keyValueRepository,
        int $pollSeconds = 2,
        int $keepAliveSeconds = 60,
        int $maxLifetimeSeconds = 300,
    ) {
        parent::__construct(
            $keyValueRepository,
            KeyValueKey::Solar,
            $pollSeconds,
            $keepAliveSeconds,
            $maxLifetimeSeconds,
        );
    }

    protected function eventName(): string
    {
        return 'solar';
    }
}
