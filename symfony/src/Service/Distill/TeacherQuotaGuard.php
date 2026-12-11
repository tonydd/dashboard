<?php

namespace App\Service\Distill;

use App\Exception\DistillTeacherException;

/**
 * Garde-fous de quota partagés par les appels au modèle enseignant (run
 * nocturne, mode « fill » et construction du brouillon de contexte).
 *
 * Avant chaque appel : lecture du quota via GET /key (le compteur est différé
 * de 6 à 10 minutes, d'où une marge de sécurité) et respect de l'intervalle
 * minimal entre deux appels (plafond de 20 requêtes/minute du palier gratuit).
 * Tout état incertain est un arrêt fail-closed : jamais de 402/403/429.
 */
final class TeacherQuotaGuard
{
    public function __construct(
        private readonly DistillSettings $settings,
        private readonly OpenRouterTeacher $teacher,
        private readonly DistillExporter $exporter,
    ) {
    }

    /**
     * Vérifie le quota avant un appel externe et renvoie l'état courant.
     * Lève une exception (arrêt du run) si le quota est épuisé, sous la marge
     * de sécurité, ou inconnu.
     *
     * @throws DistillTeacherException avec $stopRun à true dans ces cas
     */
    public function acquire(string $runId, string $targetDate): QuotaState
    {
        $quota = $this->teacher->fetchQuota();
        $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'quota_checked', [
            'quota_used' => $quota->used,
            'quota_limit' => $quota->limit,
            'quota_remaining' => $quota->remaining,
        ]));
        if (!$quota->isKnown()) {
            throw new DistillTeacherException(
                DistillTeacherException::REASON_QUOTA_UNKNOWN,
                true,
                null,
                'Quota OpenRouter inconnu : arrêt fail-closed.',
            );
        }
        $margin = $this->settings->fillQuotaMargin();
        if ($quota->remaining !== null && $quota->remaining <= $margin) {
            throw new DistillTeacherException(
                DistillTeacherException::REASON_QUOTA_EXHAUSTED,
                true,
                null,
                'Quota OpenRouter à moins de '.$margin.' requêtes restantes (marge de sécurité).',
            );
        }

        return $quota;
    }

    /** Respecte l'intervalle minimal entre deux appels externes. */
    public function throttle(?float $lastExternalCallAt): void
    {
        if ($lastExternalCallAt === null) {
            return;
        }
        $waitMicroseconds = $this->settings->requestIntervalMs() * 1000 - (int) ((microtime(true) - $lastExternalCallAt) * 1_000_000);
        if ($waitMicroseconds > 0) {
            usleep($waitMicroseconds);
        }
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function event(string $runId, string $targetDate, string $name, array $payload): array
    {
        return array_merge([
            'timestamp_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'run_id' => $runId,
            'event' => $name,
            'target_date_local' => $targetDate,
        ], $payload);
    }
}
