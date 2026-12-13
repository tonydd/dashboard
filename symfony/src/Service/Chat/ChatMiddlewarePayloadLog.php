<?php

namespace App\Service\Chat;

/**
 * Mémoire des corps exactement envoyés au middleware LLM pendant une
 * génération. ChatMiddlewareClient y consigne chaque appel, ChatStreamService
 * vide la mémoire au démarrage puis recopie le tout sur le message assistant :
 * le web et les clients natifs peuvent ainsi afficher ce que le modèle a reçu.
 *
 * Service partagé (état de requête) : le worker Messenger traite une
 * génération à la fois, et chaque génération commence par une remise à zéro.
 */
final class ChatMiddlewarePayloadLog
{
    /** @var list<array<string, mixed>> */
    private array $payloads = [];

    public function reset(): void
    {
        $this->payloads = [];
    }

    /** @param array<string, mixed> $payload corps sérialisé envoyé au middleware */
    public function record(array $payload): void
    {
        $this->payloads[] = $payload;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->payloads;
    }
}
