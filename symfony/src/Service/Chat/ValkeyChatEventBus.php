<?php

namespace App\Service\Chat;

/**
 * Implémentation Valkey du bus d'événements : une liste Redis par message
 * (chat:stream:{id}), bornée dans le temps par un TTL. La liste (et non le
 * pub/sub) permet le replay depuis le curseur 0 — le relais SSE peut arriver
 * après le début de la génération — et se nettoie toute seule.
 */
final class ValkeyChatEventBus implements ChatEventBus
{
    public const KEY_PREFIX = 'chat:stream:';
    private const TTL_SECONDS = 600;

    public function __construct(private readonly \Redis $redis, private readonly string $keyPrefix = self::KEY_PREFIX)
    {
    }

    public function publish(int $messageId, string $event, array $payload): void
    {
        $key = $this->keyPrefix.$messageId;
        $this->redis->rPush($key, json_encode([$event, $payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->redis->expire($key, self::TTL_SECONDS);
    }

    public function fetch(int $messageId, int $cursor): array
    {
        $raw = $this->redis->lRange($this->keyPrefix.$messageId, $cursor, -1);
        $events = [];
        foreach ($raw as $line) {
            $decoded = json_decode((string) $line, true, 8);
            if (is_array($decoded) && isset($decoded[0], $decoded[1]) && is_array($decoded[1])) {
                $events[] = ['event' => (string) $decoded[0], 'payload' => $decoded[1]];
            }
        }

        return $events;
    }
}
