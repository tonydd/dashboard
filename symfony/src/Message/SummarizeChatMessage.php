<?php

namespace App\Message;

/**
 * Demande de génération d'un résumé + mots-clés (mémoire indexée) pour un
 * message assistant terminé. Consommé en S4 sur le transport async.
 */
final readonly class SummarizeChatMessage
{
    public function __construct(public int $chatMessageId)
    {
    }
}
