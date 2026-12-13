<?php

namespace App\Service\Chat;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

/**
 * Calibration de l'ETA du chat, apprise sur les mesures réelles du moteur.
 *
 * llama.cpp renvoie, dans le dernier événement du flux, `usage` (jetons de
 * prompt et de sortie réels) et `timings` (débit de pré-remplissage et de
 * génération mesurés) : le middleware les transmet tels quels. Ces mesures
 * alimentent, par profil de génération ('pro', ou le niveau du message) :
 *   - le débit de génération (jetons/s) ;
 *   - le débit de pré-remplissage (jetons de prompt/s), qui donne la durée
 *     attendue avant le premier jeton ;
 *   - le ratio caractères/jeton, qui convertit un prompt en jetons.
 *
 * Les durées observées de chaque étape du pipeline (recherche, lecture des
 * pages, évaluation…) sont enregistrées de la même façon : l'ETA d'une étape
 * en cours en déduit le temps restant, y compris les étapes suivantes.
 *
 * Sans historique, des valeurs de repli volontairement larges prennent le
 * relais : mieux vaut une ETA approximative qu'aucune ETA pendant la recherche.
 */
final readonly class ChatProgressStats
{
    private const EWMA_ALPHA = 0.3;

    /** Débit de génération par défaut (jetons/s) du modèle local, avant mesure. */
    public const DEFAULT_TOKENS_PER_SECOND = 8.0;

    /** Débit de pré-remplissage par défaut (jetons de prompt/s), avant mesure. */
    public const DEFAULT_PREFILL_PER_SECOND = 40.0;

    /** Ratio caractères/jeton par défaut (texte français), avant mesure. */
    public const DEFAULT_CHARS_PER_TOKEN = 3.6;

    /** Durées par défaut des étapes (secondes), avant toute mesure. */
    private const DEFAULT_STAGE_SECONDS = [
        'planning' => 5.0,
        'search' => 10.0,
        'reading' => 12.0,
        'assessment' => 8.0,
        'tools' => 12.0,
    ];

    /**
     * Ordre des étapes par profil : l'ETA d'une étape inclut les étapes qui la
     * suivent. L'Investigation répète recherche/lecture/évaluation à chaque
     * tour ; l'ordre statique donne l'ETA du tour courant, pas celle des tours
     * restants (le nombre de tours n'est connu qu'à l'évaluation).
     */
    private const PIPELINES = [
        'pro' => ['synthesis'],
        // Niveau fusionné (standard + deep + research) : étapes de
        // l'ancienne Investigation, évaluation à chaque tour.
        'local' => ['planning', 'search', 'reading', 'assessment', 'synthesis'],
        'standard' => ['planning', 'search', 'reading', 'synthesis'],
        'deep' => ['planning', 'search', 'reading', 'synthesis'],
        'assistant' => ['tools', 'synthesis'],
        'research' => ['planning', 'search', 'reading', 'assessment', 'synthesis'],
    ];

    public function __construct(private KeyValueRepository $keyValues)
    {
    }

    /** Calibration du streaming d'un profil, prompt compris (une lecture KeyValue). */
    public function calibration(string $profile, int $promptChars): ChatStreamCalibration
    {
        $throughput = $this->throughput($profile);
        $prefill = $promptChars > 0
            ? ($promptChars / $throughput['charsPerToken']) / $throughput['prefillPerSecond']
            : 0.0;

        return new ChatStreamCalibration($throughput['tokensPerSecond'], $prefill);
    }

    /**
     * Intègre les mesures d'une génération terminée (champs absents du moteur
     * ignorés : un flux sans `timings` n'apprend rien).
     */
    public function recordGeneration(
        string $profile,
        int $charsReceived,
        ?int $completionTokens = null,
        ?int $promptTokens = null,
        ?float $promptMs = null,
        ?float $predictedPerSecond = null,
    ): void {
        $tokensPerSecond = is_numeric($predictedPerSecond) && (float) $predictedPerSecond > 0.0
            ? (float) $predictedPerSecond
            : null;
        $prefillPerSecond = is_numeric($promptMs) && (float) $promptMs > 0.0 && $promptTokens !== null && $promptTokens > 0
            ? $promptTokens / ((float) $promptMs / 1000)
            : null;
        $charsPerToken = $completionTokens !== null && $completionTokens > 0 && $charsReceived > 0
            ? $charsReceived / $completionTokens
            : null;
        if ($tokensPerSecond === null && $prefillPerSecond === null && $charsPerToken === null) {
            return;
        }

        $stored = $this->keyValues->getValue(KeyValueKey::ChatThroughputStats);
        $stored = is_array($stored) ? $stored : [];
        $entry = is_array($stored[$profile] ?? null) ? $stored[$profile] : [];
        $merge = static function (string $field, ?float $observed) use (&$entry): void {
            if ($observed === null) {
                return;
            }
            $previous = is_numeric($entry[$field] ?? null) ? (float) $entry[$field] : null;
            $entry[$field] = round($previous === null ? $observed : self::EWMA_ALPHA * $observed + (1 - self::EWMA_ALPHA) * $previous, 3);
        };
        $merge('tokensPerSecond', $tokensPerSecond);
        $merge('prefillPerSecond', $prefillPerSecond);
        $merge('charsPerToken', $charsPerToken);
        $entry['n'] = (is_int($entry['n'] ?? null) ? $entry['n'] : 0) + 1;
        $stored[$profile] = $entry;
        $this->keyValues->setValue(KeyValueKey::ChatThroughputStats, $stored);
    }

    /**
     * Temps restant indicatif d'une génération en cours (secondes) : reste de
     * l'étape courante puis étapes suivantes du profil.
     */
    public function remainingSeconds(string $profile, string $stage, float $elapsedInStage, int $expectedTokens, int $etaMaxSeconds): int
    {
        $order = self::PIPELINES[$profile] ?? ['synthesis'];
        $remaining = max(0.0, $this->stageSeconds($profile, $stage, $expectedTokens) - max(0.0, $elapsedInStage));
        $position = array_search($stage, $order, true);
        if ($position !== false) {
            foreach (array_slice($order, $position + 1) as $next) {
                $remaining += $this->stageSeconds($profile, $next, $expectedTokens);
            }
        }

        return max(0, min($etaMaxSeconds, (int) round($remaining)));
    }

    /** Durée observée d'une étape (moyenne glissante), ou repli par défaut. */
    public function stageSeconds(string $profile, string $stage, int $expectedTokens): float
    {
        $stored = $this->keyValues->getValue(KeyValueKey::ChatStageTimings);
        $average = is_array($stored) ? ($stored[$profile][$stage]['avg'] ?? null) : null;
        if (is_numeric($average) && (float) $average > 0.0) {
            return (float) $average;
        }
        if ($stage === 'synthesis') {
            // Durée de la phase de génération : longueur attendue au débit appris.
            return $expectedTokens / $this->throughput($profile)['tokensPerSecond'];
        }

        return self::DEFAULT_STAGE_SECONDS[$stage] ?? 8.0;
    }

    /** Intègre la durée réelle d'une étape terminée dans la moyenne glissante. */
    public function recordStage(string $profile, string $stage, float $seconds): void
    {
        if ($seconds <= 0.0) {
            return;
        }
        $stored = $this->keyValues->getValue(KeyValueKey::ChatStageTimings);
        $stored = is_array($stored) ? $stored : [];
        $entry = is_array($stored[$profile][$stage] ?? null) ? $stored[$profile][$stage] : [];
        $previous = is_numeric($entry['avg'] ?? null) ? (float) $entry['avg'] : null;
        $entry['avg'] = round($previous === null ? $seconds : self::EWMA_ALPHA * $seconds + (1 - self::EWMA_ALPHA) * $previous, 2);
        $entry['n'] = (is_int($entry['n'] ?? null) ? $entry['n'] : 0) + 1;
        $stored[$profile][$stage] = $entry;
        $this->keyValues->setValue(KeyValueKey::ChatStageTimings, $stored);
    }

    /**
     * @return array{tokensPerSecond: float, prefillPerSecond: float, charsPerToken: float}
     */
    private function throughput(string $profile): array
    {
        $stored = $this->keyValues->getValue(KeyValueKey::ChatThroughputStats);
        $entry = is_array($stored) && is_array($stored[$profile] ?? null) ? $stored[$profile] : [];
        $read = static function (string $field, float $default) use ($entry): float {
            $value = $entry[$field] ?? null;

            return is_numeric($value) && (float) $value > 0.0 ? (float) $value : $default;
        };

        return [
            'tokensPerSecond' => $read('tokensPerSecond', self::DEFAULT_TOKENS_PER_SECOND),
            'prefillPerSecond' => $read('prefillPerSecond', self::DEFAULT_PREFILL_PER_SECOND),
            'charsPerToken' => $read('charsPerToken', self::DEFAULT_CHARS_PER_TOKEN),
        ];
    }
}
