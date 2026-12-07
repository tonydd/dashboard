<?php

namespace App\Message;

/**
 * Demande de génération d'une réponse assistant pour un message.
 * $pushDeviceId : appareil push à l'origine de la requête (header
 * X-Push-Installation), notifié à la fin de la génération ; null = aucun.
 * $attempt : tentative en cours (incrémentée à chaque attente « modèle
 * indisponible ») pour borner les relances automatiques.
 */
final readonly class GenerateChatReply
{
    /** Délai entre deux tentatives quand le modèle local est indisponible. */
    public const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        public int $chatMessageId,
        public ?int $pushDeviceId = null,
        public int $attempt = 0,
    ) {
    }
}
