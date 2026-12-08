<?php

namespace App\Service\Chat;

/**
 * Calibration d'une génération, lue une fois avant la boucle de streaming :
 * débit attendu et durée attendue du pré-remplissage pour le profil courant.
 * Les valeurs viennent de ChatProgressStats (mesures `timings` du moteur), et
 * restent à zéro tant qu'aucune mesure n'a été enregistrée.
 */
final readonly class ChatStreamCalibration
{
    public function __construct(
        private float $tokensPerSecond = 0.0,
        private float $prefillSeconds = 0.0,
    ) {
    }

    /**
     * @return array{progress: int, tokens_estimated: int, eta_seconds: int|null}
     */
    public function compute(
        int $tokensReceived,
        int $expectedTokens,
        float $startedAt,
        ?float $firstTokenAt,
        int $etaMaxSeconds = ChatStreamProgress::ETA_MAX_SECONDS,
    ): array {
        return ChatStreamProgress::compute(
            $tokensReceived,
            $expectedTokens,
            $startedAt,
            $firstTokenAt,
            null,
            $etaMaxSeconds,
            $this->prefillSeconds,
            $this->tokensPerSecond,
        );
    }
}
