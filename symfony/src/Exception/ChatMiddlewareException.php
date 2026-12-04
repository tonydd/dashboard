<?php

namespace App\Exception;

/**
 * Erreur du middleware LLM local (phase 1 sur .59).
 * $reason distingue le verrou global (409, génération déjà en cours) du
 * backend indisponible (503) et des autres erreurs.
 */
final class ChatMiddlewareException extends \RuntimeException
{
    public const REASON_BUSY = 'busy';
    public const REASON_UNAVAILABLE = 'unavailable';
    public const REASON_ERROR = 'error';

    public function __construct(
        public readonly string $reason,
        string $message = 'Erreur du middleware LLM.',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
