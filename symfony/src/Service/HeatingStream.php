<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

/**
 * SSE loop for the heating endpoint (/api/heating/stream); see
 * AbstractKeyValueStream for the shared behaviour.
 */
final class HeatingStream extends AbstractKeyValueStream
{
    public function __construct(
        KeyValueRepository $keyValueRepository,
        int $pollSeconds = 2,
        int $keepAliveSeconds = 60,
        int $maxLifetimeSeconds = 300,
    ) {
        parent::__construct(
            $keyValueRepository,
            KeyValueKey::Heating,
            $pollSeconds,
            $keepAliveSeconds,
            $maxLifetimeSeconds,
        );
    }

    protected function eventName(): string
    {
        return 'heating';
    }
}
