<?php

namespace App\Service\Chat;

/**
 * Implémentation en mémoire du bus d'événements, liée à l'environnement de
 * test (pas de Valkey en CI) : worker et relais partagent le conteneur,
 * donc la même instance.
 */
final class InMemoryChatEventBus implements ChatEventBus
{
    /** @var array<int, list<string>> */
    private array $events = [];

    public function publish(int $messageId, string $event, array $payload): void
    {
        $this->events[$messageId][] = json_encode([$event, $payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function fetch(int $messageId, int $cursor): array
    {
        $raw = array_slice($this->events[$messageId] ?? [], $cursor);
        $events = [];
        foreach ($raw as $line) {
            $decoded = json_decode($line, true, 8);
            if (is_array($decoded) && isset($decoded[0], $decoded[1]) && is_array($decoded[1])) {
                $events[] = ['event' => (string) $decoded[0], 'payload' => $decoded[1]];
            }
        }

        return $events;
    }
}
