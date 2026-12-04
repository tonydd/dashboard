<?php

namespace App\Message;

/**
 * Demande de génération d'une réponse assistant pour un message.
 * Le handler arrivera en S2 (génération) ; le routage async est posé dès S1.
 */
final readonly class GenerateChatReply
{
    public function __construct(public int $chatMessageId)
    {
    }
}
