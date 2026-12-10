<?php

namespace App\Exception;

/**
 * Base de données des conversations indisponible ou schéma inattendu : le run
 * s'arrête sans deviner ni deviner de chemin de repli.
 */
final class DistillSourceException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message = 'Source des conversations indisponible.',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
