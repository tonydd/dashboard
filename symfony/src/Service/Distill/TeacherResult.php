<?php

namespace App\Service\Distill;

/**
 * Réponse du modèle enseignant, avec les métadonnées nécessaires à l'audit :
 * modèle effectivement servi, fournisseur, identifiant de requête, latence et
 * consommation de jetons. La réponse n'est jamais une vérité terrain.
 */
final readonly class TeacherResult
{
    public function __construct(
        public string $content,
        public ?string $provider,
        public string $requestedModel,
        public ?string $actualModel,
        public ?string $requestId,
        public int $latencyMs,
        public ?int $promptTokens = null,
        public ?int $completionTokens = null,
    ) {
    }
}
