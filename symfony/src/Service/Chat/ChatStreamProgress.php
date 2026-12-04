<?php

namespace App\Service\Chat;

/**
 * Calcul indicatif de la progression et de l'ETA d'une génération streamée.
 * Le nombre de tokens de sortie n'est pas connu à l'avance : il est estimé
 * depuis les caractères reçus (~4 caractères par token), comme dans
 * l'ancien agent de recherche local.
 */
final class ChatStreamProgress
{
    /** Progression de base atteinte quand la génération démarre (après recherche). */
    public const BASE_PROGRESS = 35;

    /** Progression maximale atteinte par l'estimation avant la fin réelle. */
    public const MAX_PROGRESS = 95;

    /**
     * @param int $charsReceived caractères de la réponse reçus jusqu'ici
     * @param int $maxTokens borne de tokens de la génération (max_tokens demandés)
     * @param float $startedAt horodatage (microtime(true)) du début de la génération
     * @param float|null $now horodatage courant (injectable pour les tests)
     * @return array{progress: int, tokens_estimated: int, eta_seconds: int|null}
     */
    public static function compute(int $charsReceived, int $maxTokens, float $startedAt, ?float $now = null): array
    {
        $tokensEstimated = max(1, intdiv($charsReceived, 4));
        $progress = min(self::MAX_PROGRESS, self::BASE_PROGRESS + intdiv(60 * $tokensEstimated, max(1, $maxTokens)));
        $elapsed = max(0.1, ($now ?? microtime(true)) - $startedAt);
        $rate = $tokensEstimated / $elapsed; // tokens/s estimés
        $remaining = max(0, $maxTokens - $tokensEstimated);
        $etaSeconds = $rate > 0 ? (int) ($remaining / $rate) : null;

        return [
            'progress' => $progress,
            'tokens_estimated' => $tokensEstimated,
            'eta_seconds' => $etaSeconds,
        ];
    }
}
