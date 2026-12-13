<?php

namespace App\Service\Distill;

use App\Exception\DistillTeacherException;

/**
 * Boucle du mode « fill » : exploiter le quota quotidien du modèle enseignant
 * (50 requêtes par jour UTC, 20 par minute) même quand aucun tour de chat
 * n'est à distiller.
 *
 * Les tâches sont 100 % synthétiques (voir SyntheticTaskGenerator : aucune
 * donnée utilisateur n'est lue ni transmise). Gouvernance du quota :
 *
 * - lecture du compteur via GET /key avant CHAQUE appel, arrêt si le reste
 *   descend à DISTILL_FILL_QUOTA_MARGIN (le compteur est différé de 6 à 10 min) ;
 * - rythme plafonné par requestIntervalMs (≥ 3 s par défaut, 20 req/min) ;
 * - plafond de DISTILL_FILL_MAX_PER_DAY appels par jour UTC ;
 * - 402/403/429 et tout état incertain : arrêt fail-closed ;
 * - chaque appel est journalisé ; l'état passe par CheckpointStore : une
 *   reprise ne repaie JAMAIS un appel externe déjà obtenu ; aucun rejeu local.
 */
class FillRunner
{
    public function __construct(
        private readonly DistillSettings $settings,
        private readonly SyntheticTaskGenerator $generator,
        private readonly OpenRouterTeacher $teacher,
        private readonly TeacherQuotaGuard $guard,
        private readonly CheckpointStore $store,
        private readonly DistillExporter $exporter,
        private readonly ImportedTaskLoader $imports,
    ) {
    }

    /**
     * @param array<int, string> $inputPaths fichiers JSONL de tâches écrites à la main,
     *                                    exécutées avant les tâches synthétiques
     *
     * @return array<string, mixed> résumé du run (compteurs, motif d'arrêt, chemins)
     */
    public function run(bool $live, ?string $until = null, ?int $max = null, ?string $targetDate = null, array $inputPaths = []): array
    {
        $timezone = new \DateTimeZone($this->settings->timezone());
        $startedAt = new \DateTimeImmutable('now', $timezone);
        $deadline = (new DistillWindow($this->settings->timezone(), $this->settings->deadline()))->deadline($until, $startedAt);
        if ($targetDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $targetDate)) {
            throw new \InvalidArgumentException('Journée locale invalide : '.$targetDate.' (attendu AAAA-MM-JJ).');
        }
        $targetDate ??= $startedAt->format('Y-m-d');
        $runId = 'fill-'.$targetDate.'-'.$startedAt->format('Ymd\THis');

        if ($live && ($errors = $this->settings->openRouterConfigurationErrors()) !== []) {
            throw new DistillTeacherException(
                DistillTeacherException::REASON_NO_COMPLIANT_PROVIDER,
                true,
                null,
                'Configuration OpenRouter incomplète : '.implode(',', $errors),
            );
        }

        // Tâches écrites à la main : validées avant tout état, journal ou appel,
        // pour qu'un fichier fautif n'écrive rien et ne consomme aucun quota.
        $imported = $inputPaths === [] ? [] : $this->imports->load($inputPaths);

        $state = $this->store->load($targetDate);
        $counters = ['planned' => 0, 'imported' => count($imported), 'requested' => 0, 'succeeded' => 0, 'already_done' => 0, 'dry_run' => 0, 'failed' => 0, 'exported' => 0];
        $stopReason = 'tasks_exhausted';
        $quota = new QuotaState();

        $this->exporter->logEvent($targetDate, $this->guard->event($runId, $targetDate, 'fill_started', [
            'status' => 'started',
            'details' => [
                'live' => $live,
                'deadline_local' => $deadline->format('Y-m-d H:i'),
                'timezone' => $this->settings->timezone(),
                'max' => $max,
                'imported' => count($imported),
            ],
        ]));

        $planned = min($max ?? $this->settings->fillMaxPerDay(), $this->settings->fillMaxPerDay());
        // Les tâches importées passent en premier : une tâche écrite à la main
        // ne doit pas être perdue si le quota ou l'échéance coupe le run.
        $tasks = array_merge($imported, $this->generator->tasks($planned));
        $counters['planned'] = count($tasks);
        $lastExternalCallAt = null;
        // Tâches synthétiques déjà abouties aujourd'hui (runs précédents) : le
        // plafond journalier les comptabilise en plus des appels du run courant.
        $completedToday = count(array_filter(
            $state->exportableSyntheticTurns(),
            static fn (array $entry): bool => str_starts_with((string) ($entry['created_at_utc'] ?? ''), gmdate('Y-m-d')),
        ));

        foreach ($tasks as $index => $task) {
            if (new \DateTimeImmutable('now', $timezone) >= $deadline) {
                $stopReason = 'deadline_reached';
                break;
            }
            $turnHash = $this->taskHash($targetDate, $task);
            $existing = $state->turn($turnHash);
            if (($existing['status'] ?? null) === DayState::STATUS_COMPLETED && isset($existing['teacher']['content'])) {
                // Un appel déjà payé n'est jamais rejoué (état de reprise).
                ++$counters['already_done'];
                continue;
            }

            if (!$live) {
                // Simulation : aucune requête, rien n'est figé dans l'état.
                ++$counters['dry_run'];
                $state->putTurn($turnHash, [
                    'origin' => 'synthetic',
                    'topic' => $task['topic'],
                    'seed' => $task['seed'],
                    'status' => DayState::STATUS_DRY_RUN,
                    'reason_code' => 'dry_run',
                ]);
                $this->exporter->logEvent($targetDate, $this->guard->event($runId, $targetDate, 'fill_task_dry_run', [
                    'turn_id_hash' => $turnHash,
                    'status' => 'dry_run',
                    'details' => ['topic' => $task['topic']],
                ]));
                continue;
            }

            try {
                $quota = $this->guard->acquire($runId, $targetDate);
                // Plafond par jour UTC : tâches déjà abouties aujourd'hui + appels
                // du run courant, jamais au-delà de DISTILL_FILL_MAX_PER_DAY.
                if ($counters['requested'] + $completedToday >= $this->settings->fillMaxPerDay()) {
                    $stopReason = 'daily_cap_reached';
                    break;
                }
                $this->guard->throttle($lastExternalCallAt);
                $lastExternalCallAt = microtime(true);
                $result = $this->teacher->complete($task['messages']);
                ++$counters['requested'];
            } catch (DistillTeacherException $e) {
                ++$counters['failed'];
                if ($e->stopRun || $e->reason === DistillTeacherException::REASON_EMPTY_ANSWER) {
                    // État ambigu ou quota incertain : rien n'est figé, la
                    // reprise pourra retenter la même tâche.
                    $stopReason = $e->reason;
                    break;
                }
                $this->exporter->logEvent($targetDate, $this->guard->event($runId, $targetDate, 'fill_task_failed', [
                    'turn_id_hash' => $turnHash,
                    'status' => 'failed',
                    'reason_code' => $e->reason,
                    'retry_after_seconds' => $e->retryAfterSeconds,
                ]));
                continue;
            }

            $entry = [
                'origin' => 'synthetic',
                'topic' => $task['topic'],
                'seed' => $task['seed'],
                'status' => DayState::STATUS_COMPLETED,
                'created_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
                'training_messages' => $task['messages'],
                'teacher' => [
                    'content' => $result->content,
                    'policy' => $this->settings->providerPolicy(),
                    'provider' => $result->provider,
                    'requested_model' => $result->requestedModel,
                    'actual_model' => $result->actualModel,
                    'request_id' => $result->requestId,
                    'latency_ms' => $result->latencyMs,
                    'prompt_tokens' => $result->promptTokens,
                    'completion_tokens' => $result->completionTokens,
                ],
                // Aucun rejeu local en mode fill : le pipeline le marque
                // explicitement (contrat d'export « synthetic_no_replay »).
                'local' => [
                    'content' => '',
                    'model' => $this->settings->localModelLabel(),
                    'latency_ms' => 0,
                    'pipeline' => 'synthetic_no_replay',
                    'prompt_template_hash' => null,
                    'retrieval_snapshot_hash' => null,
                ],
                'privacy' => [
                    'anonymized' => true,
                    'post_scan_passed' => true,
                    'redaction_count' => 0,
                    'redaction_types' => [],
                    'redaction_confidence' => null,
                ],
                'retrieval' => [
                    'snapshot_hash' => '',
                    'context_equivalence' => 'none',
                    'sources' => [],
                ],
                'context' => [
                    'truncated' => false,
                    'truncation_reason' => null,
                ],
            ];
            $state->putTurn($turnHash, $entry);
            $this->store->save($state);
            ++$counters['succeeded'];

            $export = $this->exporter->exportDay($state);
            $counters['exported'] = $export['exported'];
            $this->exporter->logEvent($targetDate, $this->guard->event($runId, $targetDate, 'fill_task_succeeded', [
                'turn_id_hash' => $turnHash,
                'status' => 'completed',
                'model' => $result->actualModel,
                'provider' => $result->provider,
                'latency_ms' => $result->latencyMs,
                'prompt_tokens' => $result->promptTokens,
                'completion_tokens' => $result->completionTokens,
                'records_exported' => $export['exported'],
                'details' => ['topic' => $task['topic']],
            ]));
        }

        $export = $this->exporter->exportDay($state);
        $counters['exported'] = $export['exported'];
        $state->run = [
            'run_id' => $runId,
            'kind' => 'fill',
            'live' => $live,
            'started_at_utc' => $startedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'finished_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'stop_reason' => $stopReason,
            'counters' => $counters,
        ];
        $this->store->save($state);

        $this->exporter->logEvent($targetDate, $this->guard->event($runId, $targetDate, 'fill_completed', [
            'status' => 'completed',
            'records_exported' => $counters['exported'],
            'quota_used' => $quota->used,
            'quota_limit' => $quota->limit,
            'quota_remaining' => $quota->remaining,
            'details' => [
                'stop_reason' => $stopReason,
                'counters' => $counters,
                'dataset_path' => $this->exporter->datasetPath($targetDate),
                'log_path' => $this->exporter->logPath($targetDate),
            ],
        ]));

        return [
            'run_id' => $runId,
            'target_date' => $targetDate,
            'live' => $live,
            'stop_reason' => $stopReason,
            'counters' => $counters,
            'dataset_path' => $this->exporter->datasetPath($targetDate),
            'log_path' => $this->exporter->logPath($targetDate),
            'quota' => ['used' => $quota->used, 'limit' => $quota->limit, 'remaining' => $quota->remaining],
            'rejected_records' => $export['rejected'],
        ];
    }

    /**
     * Empreinte déterministe d'une tâche synthétique : même sujet, même graine
     * et mêmes messages donnent la même clé d'état, à tout run.
     *
     * @param array<string, mixed> $task
     */
    private function taskHash(string $targetDate, array $task): string
    {
        return 'fill:'.hash('sha256', 'synthetic|'.$targetDate.'|'.$task['topic'].'|'.$task['seed'].'|'.json_encode($task['messages'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
