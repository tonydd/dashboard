<?php

namespace App\Service\Chat;

/**
 * Calcul indicatif de la progression et de l'ETA d'une génération streamée.
 * Le nombre de tokens de sortie n'est pas connu à l'avance : il est estimé
 * depuis les caractères reçus (~4 caractères par token), et la progression
 * se base sur une longueur ATTENDUE de réponse (moyenne glissante par
 * profil, max_tokens en l'absence d'historique) — sinon la barre ne
 * reflète jamais une réponse plus courte que le plafond.
 *
 * L'ETA est calculé sur le débit depuis le PREMIER token (le temps de
 * première token, très variable, faussait complètement l'estimation — des
 * ETA de plusieurs jours ont été observés en production). Il reste masqué
 * tant que le débit n'est pas fiable, et plafonné.
 */
final class ChatStreamProgress
{
    /** Progression de base atteinte quand la génération démarre (après recherche). */
    public const BASE_PROGRESS = 35;

    /** Progression maximale atteinte par l'estimation avant la fin réelle. */
    public const MAX_PROGRESS = 95;

    /** Tokens estimés minimum avant d'afficher un ETA (débit encore instable avant). */
    public const ETA_MIN_TOKENS = 12;

    /** ETA maximale affichée, en secondes. */
    public const ETA_MAX_SECONDS = 300;

    /**
     * Plafond d'ETA du mode Investigation : la réponse finale arrive après
     * plusieurs tours de recherche, une ETA plafonnée à 5 min serait fausse
     * très tôt dans la génération.
     */
    public const ETA_MAX_SECONDS_INVESTIGATION = 1800;

    /**
     * @param int $charsReceived caractères de la réponse reçus jusqu'ici
     * @param int $expectedTokens longueur attendue de la réponse (moyenne glissante, plafonnée par max_tokens)
     * @param float $startedAt horodatage (microtime(true)) du début de la génération
     * @param float|null $firstTokenAt horodatage du premier token reçu, null tant qu'aucun token n'est arrivé
     * @param float|null $now horodatage courant (injectable pour les tests)
     * @param int $etaMaxSeconds plafond d'ETA affichée (défaut : 5 min, investigation : 30 min)
     * @return array{progress: int, tokens_estimated: int, eta_seconds: int|null}
     */
    public static function compute(int $charsReceived, int $expectedTokens, float $startedAt, ?float $firstTokenAt = null, ?float $now = null, int $etaMaxSeconds = self::ETA_MAX_SECONDS): array
    {
        $tokensEstimated = max(1, intdiv($charsReceived, 4));
        $progress = min(self::MAX_PROGRESS, self::BASE_PROGRESS + intdiv(60 * $tokensEstimated, max(1, $expectedTokens)));

        // Débit mesuré depuis le premier token : le temps de première token
        // (recherche, prompt processing) ne dit rien du débit de génération.
        $rateSince = $firstTokenAt ?? $startedAt;
        $now ??= microtime(true);
        $elapsed = max(0.1, $now - $rateSince);
        $rate = $tokensEstimated / $elapsed; // tokens/s estimés
        $remaining = max(0, $expectedTokens - $tokensEstimated);

        // ETA masqué tant qu'il n'y a pas assez de tokens pour estimer un
        // débit stable, puis plafonné pour éviter les valeurs absurdes.
        $etaSeconds = null;
        if ($tokensEstimated >= self::ETA_MIN_TOKENS && $rate > 0) {
            $etaSeconds = min($etaMaxSeconds, (int) ($remaining / $rate));
        }

        return [
            'progress' => $progress,
            'tokens_estimated' => $tokensEstimated,
            'eta_seconds' => $etaSeconds,
        ];
    }
}
