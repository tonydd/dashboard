<?php

namespace App\Exception;

/**
 * Erreur de l'API Mistral (mode pro). $reason distingue une clé absente
 * (missing_key), un rate-limit / quota atteint (429) et les autres erreurs.
 * Ne jamais inclure la clé API dans le message.
 */
final class MistralApiException extends \RuntimeException
{
    public const REASON_MISSING_KEY = 'missing_key';
    public const REASON_RATE_LIMIT = 'rate_limit';
    public const REASON_ERROR = 'error';

    public function __construct(
        public readonly string $reason,
        string $message = 'Erreur de l’API Mistral.',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
