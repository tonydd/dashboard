<?php

namespace App\Service\Chat;

/**
 * Calcul indicatif de la progression et de l'ETA d'une génération streamée.
 *
 * Les jetons sont ceux réellement reçus (un événement SSE de llama.cpp = un
 * jeton), et la longueur ATTENDUE de la réponse est une moyenne glissante par
 * profil (ChatReplyTokensStats) : progression et ETA se comparent donc à des
 * jetons réels au lieu d'une estimation depuis les caractères.
 *
 * L'ETA couvre les deux phases de la génération :
 *   - avant le premier jeton, le prompt processing (pré-remplissage) : durée
 *     attendue calibrée sur les mesures `timings` du moteur (ChatProgressStats),
 *     plus la génération attendue au débit appris — l'ETA existe donc dès la
 *     première seconde, au lieu de rester masqué ;
 *   - après le premier jeton, le débit observé (jetons reçus / temps écoulé
 *     depuis le premier jeton), qui ignore le temps de pré-remplissage.
 *
 * L'ETA reste masqué tant que ni le débit observé ni le débit appris ne sont
 * exploitables, et plafonné pour éviter les valeurs absurdes.
 */
final class ChatStreamProgress
{
    /** Progression de base atteinte quand la génération démarre (après recherche). */
    public const BASE_PROGRESS = 35;

    /** Progression maximale atteinte par l'estimation avant la fin réelle. */
    public const MAX_PROGRESS = 95;

    /** Jetons minimum avant d'afficher l'ETA sur le seul débit observé. */
    public const ETA_MIN_TOKENS = 12;

    /** ETA maximale affichée, en secondes. */
    public const ETA_MAX_SECONDS = 300;

    /**
     * Plafond d'ETA du mode local (fusion des anciens Recherche, Réflexion et
     * Investigation) : la réponse finale arrive après un à quatre tours de
     * recherche, une ETA plafonnée à 5 min serait fausse très tôt dans la
     * génération.
     */
    public const ETA_MAX_SECONDS_LOCAL = 1800;

    /**
     * @param int $tokensReceived jetons déjà reçus (événements SSE du moteur)
     * @param int $expectedTokens longueur attendue de la réponse (moyenne glissante, plafonnée par max_tokens)
     * @param float $startedAt horodatage (microtime(true)) du début de la génération (envoi du prompt)
     * @param float|null $firstTokenAt horodatage du premier jeton reçu, null tant qu'aucun jeton n'est arrivé
     * @param float|null $now horodatage courant (injectable pour les tests)
     * @param int $etaMaxSeconds plafond d'ETA affichée (défaut : 5 min, investigation : 30 min)
     * @param float $prefillSeconds durée attendue du pré-remplissage (0 = inconnue)
     * @param float $fallbackTokensPerSecond débit appris du profil (0 = inconnu), utilisé avant d'avoir assez de mesures
     * @return array{progress: int, tokens_estimated: int, eta_seconds: int|null}
     */
    public static function compute(
        int $tokensReceived,
        int $expectedTokens,
        float $startedAt,
        ?float $firstTokenAt = null,
        ?float $now = null,
        int $etaMaxSeconds = self::ETA_MAX_SECONDS,
        float $prefillSeconds = 0.0,
        float $fallbackTokensPerSecond = 0.0,
    ): array {
        $tokensReceived = max(0, $tokensReceived);
        $progress = min(self::MAX_PROGRESS, self::BASE_PROGRESS + intdiv(60 * $tokensReceived, max(1, $expectedTokens)));
        $remaining = max(0, $expectedTokens - $tokensReceived);
        $now ??= microtime(true);
        $fallbackRate = $fallbackTokensPerSecond > 0.0 ? $fallbackTokensPerSecond : null;

        if ($firstTokenAt === null) {
            // Pré-remplissage : attente du premier jeton (calibrée) + génération
            // attendue au débit appris. Sans calibration connue, pas d'ETA.
            $untilFirstToken = $prefillSeconds > 0.0 ? max(0.0, $prefillSeconds - ($now - $startedAt)) : null;
            $generation = $fallbackRate === null ? null : $remaining / $fallbackRate;
            $eta = null;
            if ($untilFirstToken !== null || $generation !== null) {
                $eta = (int) round(($untilFirstToken ?? 0.0) + ($generation ?? 0.0));
            }

            return [
                'progress' => $progress,
                'tokens_estimated' => $tokensReceived,
                'eta_seconds' => $eta === null ? null : min($etaMaxSeconds, $eta),
            ];
        }

        $elapsed = max(0.1, $now - $firstTokenAt);
        $rate = $tokensReceived / $elapsed; // jetons/s observés
        if ($tokensReceived < self::ETA_MIN_TOKENS && $fallbackRate !== null) {
            // Trop peu de jetons pour un débit fiable : le débit appris du profil
            // (mesures `timings` du moteur) donne une ETA utilisable tout de suite.
            $rate = $fallbackRate;
        }
        $eta = $rate > 0.0 && ($tokensReceived >= self::ETA_MIN_TOKENS || $fallbackRate !== null)
            ? min($etaMaxSeconds, (int) ($remaining / $rate))
            : null;

        return [
            'progress' => $progress,
            'tokens_estimated' => $tokensReceived,
            'eta_seconds' => $eta,
        ];
    }

    /**
     * Taille du prompt en caractères : base de l'estimation du pré-remplissage
     * (jetons de prompt ≈ caractères / ratio appris du profil).
     *
     * @param array<int, array{role?: string, content?: string}> $messages
     */
    public static function promptChars(array $messages): int
    {
        $chars = 0;
        foreach ($messages as $message) {
            $chars += mb_strlen((string) ($message['content'] ?? ''));
        }

        return $chars;
    }
}
