<?php

namespace App\Service\Chat;

/**
 * Bus d'événements d'une génération de réponse (SSE created/stage/token/
 * waiting/done/error) entre le worker Messenger, qui publie, et le flux SSE
 * du ChatController, qui lit. Sans lecteur connecté, les événements sont
 * simplement ignorés : le contenu est persisté en base par le worker.
 */
interface ChatEventBus
{
    /**
     * @param array<string, mixed> $payload
     */
    public function publish(int $messageId, string $event, array $payload): void;

    /**
     * Événements publiés après $cursor (compteur d'événements déjà lus,
     * ordre d'arrivée). Le curseur avance d'autant d'événements retournés.
     *
     * @return list<array{event: string, payload: array<string, mixed>}>
     */
    public function fetch(int $messageId, int $cursor): array;
}
