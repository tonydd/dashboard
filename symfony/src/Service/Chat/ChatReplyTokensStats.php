<?php

namespace App\Service\Chat;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

/**
 * Longueur attendue des réponses du chat, par profil de génération ('pro',
 * ou le niveau du message : standard/deep). Moyenne glissante EWMA stockée
 * dans KeyValue : la progression et l'ETA se calent sur la longueur réelle
 * des réponses au lieu du plafond max_tokens, que les réponses atteignent
 * presque jamais (barre figée à mi-course, ETA surestimé).
 */
final readonly class ChatReplyTokensStats
{
    private const EWMA_ALPHA = 0.3;

    /** Plancher de l'attendu : évite une division quasi nulle sur réponses très courtes. */
    public const MIN_EXPECTED = 150;

    public function __construct(private KeyValueRepository $keyValues)
    {
    }

    /**
     * Longueur attendue pour un profil : moyenne glissante plafonnée par
     * max_tokens, ou max_tokens tant qu'il n'y a pas d'historique.
     */
    public function expected(string $profile, int $maxTokens): int
    {
        $rolling = $this->keyValues->getValue(KeyValueKey::ChatReplyTokensRolling);
        $avg = is_array($rolling) ? ($rolling[$profile]['avg'] ?? null) : null;
        if (!is_numeric($avg) || (float) $avg <= 0.0) {
            return $maxTokens;
        }

        return (int) min($maxTokens, max(self::MIN_EXPECTED, (float) $avg));
    }

    /** Intègre la longueur réelle d'une réponse terminée dans la moyenne glissante. */
    public function record(string $profile, int $tokens): void
    {
        $rolling = $this->keyValues->getValue(KeyValueKey::ChatReplyTokensRolling);
        $rolling = is_array($rolling) ? $rolling : [];
        $avg = is_numeric($rolling[$profile]['avg'] ?? null) ? (float) $rolling[$profile]['avg'] : null;
        $count = is_int($rolling[$profile]['n'] ?? null) ? $rolling[$profile]['n'] : 0;
        $avg = $avg === null
            ? (float) $tokens
            : self::EWMA_ALPHA * $tokens + (1 - self::EWMA_ALPHA) * $avg;
        $rolling[$profile] = ['avg' => round($avg, 1), 'n' => $count + 1];
        $this->keyValues->setValue(KeyValueKey::ChatReplyTokensRolling, $rolling);
    }
}
