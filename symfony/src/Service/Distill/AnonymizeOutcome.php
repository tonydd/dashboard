<?php

namespace App\Service\Distill;

/**
 * Résultat d'une anonymisation : message anonymisé, métadonnées de caviardage
 * (jamais la correspondance permettant de réidentifier) et verdict du scan
 * de contrôle post-caviardage.
 */
final readonly class AnonymizeOutcome
{
    /**
     * @param array<int, array{role: string, content: string}> $messages version anonymisée du préfixe
     * @param array<int, string>                              $redactionTypes types rencontrés, sans doublon
     */
    public function __construct(
        public array $messages,
        public int $redactionCount,
        public array $redactionTypes,
        public float $confidence,
        public bool $scanPassed,
        public ?string $failureReason = null,
    ) {
    }
}
