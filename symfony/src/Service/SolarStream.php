<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

/**
 * Server-side loop behind the solar SSE endpoint (/api/solar/stream): it reads
 * the stored production value and pushes an event whenever it changes, so the
 * dashboard tablet does not have to poll the API. The loop stops after
 * $maxLifetimeSeconds to recycle the Apache worker; the browser's
 * EventSource then reconnects transparently.
 */
final class SolarStream
{
    public function __construct(
        private readonly KeyValueRepository $keyValueRepository,
        private readonly int $pollSeconds = 2,
        // Matches the collector's max interval between two pushes (60 s), so
        // the keep-alive never fires faster than data can arrive.
        private readonly int $keepAliveSeconds = 60,
        private readonly int $maxLifetimeSeconds = 300,
    ) {
    }

    public function run(callable $emit): void
    {
        $startedAt = time();
        $lastPayload = null;
        $lastActivity = time();

        do {
            $payload = json_encode($this->keyValueRepository->getValue(KeyValueKey::Solar) ?? []);
            if ($payload !== $lastPayload) {
                $emit("event: solar\ndata: {$payload}\n\n");
                $lastPayload = $payload;
                $lastActivity = time();
            } elseif (time() - $lastActivity >= $this->keepAliveSeconds) {
                // Comment line: keeps the reverse proxies from timing out on an
                // idle connection without emitting a real event. Sent only
                // after a full interval without any change or push.
                $emit(": keep-alive\n\n");
                $lastActivity = time();
            }

            if (connection_aborted() || time() - $startedAt >= $this->maxLifetimeSeconds) {
                return;
            }
            sleep($this->pollSeconds);
        } while (true);
    }
}
