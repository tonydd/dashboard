<?php

namespace App\Service\Distill;

/**
 * État du quota gratuit OpenRouter pour la journée UTC en cours, tel que
 * renvoyé par `GET /api/v1/key`. Les valeurs sont null quand l'API ne fournit
 * pas le compteur : l'appelant traite alors l'état comme inconnu (arrêt sûr).
 */
final readonly class QuotaState
{
    public function __construct(
        public ?int $used = null,
        public ?int $limit = null,
        public ?int $remaining = null,
    ) {
    }

    public function isKnown(): bool
    {
        return $this->remaining !== null;
    }

    public function allowsAnotherRequest(): bool
    {
        return $this->remaining === null || $this->remaining > 0;
    }
}
