<?php

namespace App\Service\Distill;

use App\Enum\ChatMessageLevel;
use App\Exception\ChatMiddlewareException;
use App\Exception\DistillSourceException;
use App\Exception\DistillTeacherException;
use App\Service\Chat\ChatResearchService;

/**
 * Orchestrateur du run nocturne de distillation.
 *
 * Un tour utilisateur terminé de la journée ciblée donne au plus un
 * enregistrement candidat :
 *   1. lecture en lecture seule du préfixe de conversation ;
 *   2. caviardage local et scan de contrôle, avant tout appel externe ;
 *   3. récupération web unique (SearXNG + extraction plein texte) ;
 *   4. appel du modèle enseignant OpenRouter, avec politique stricte ;
 *   5. rejeu local LFM3 avec le même prompt et le même cliché de récupération ;
 *   6. export JSONL déterministe et journal d'exécution.
 *
 * L'état est enregistré après chaque étape coûteuse : une reprise ne redemande
 * jamais un appel enseignant déjà obtenu et ne réécrit jamais deux fois la même
 * ligne d'export.
 */
final class DistillRunner
{
    private const ESTIMATED_CHARS_PER_TOKEN = 4;

    /** Fenêtre d'historique transmise aux modèles, alignée sur ChatResearchService::HISTORY_MESSAGES. */
    private const HISTORY_MESSAGES = 8;

    private const EMPTY_PROMPT_HASH = 'sha256:';

    /**
     * Statuts qui autorisent une nouvelle tentative : un tour en attente de
     * réponse, un résultat enseignant sans rejeu local, ou une simple
     * simulation (qui ne doit jamais figer un tour).
     */
    private const RETRYABLE_STATUSES = [
        DayState::STATUS_PENDING,
        DayState::STATUS_TEACHER_SUCCEEDED,
        DayState::STATUS_DRY_RUN,
    ];

    public function __construct(
        private readonly DistillSettings $settings,
        private readonly TurnReader $reader,
        private readonly Anonymizer $anonymizer,
        private readonly ChatResearchService $research,
        private readonly OpenRouterTeacher $teacher,
        private readonly CheckpointStore $store,
        private readonly DistillExporter $exporter,
    ) {
    }

    /**
     * @return array<string, mixed> résumé du run (compteurs, motif d'arrêt, chemins)
     */
    public function run(DistillRunRequest $request): array
    {
        $timezone = new \DateTimeZone($this->settings->timezone());
        $startedAt = new \DateTimeImmutable('now', $timezone);
        $deadline = $this->deadline($request->until, $startedAt);
        if ($request->oldest) {
            $oldestAt = $this->reader->oldestMessageAtUtc();
            if ($oldestAt === null) {
                throw new DistillSourceException('source_empty', 'Aucun message de chat dans la base source.');
            }
            $targetDate = $this->window()->localDateOf($oldestAt);
        } else {
            $targetDate = $request->targetDate ?? $this->nextTargetDate($startedAt);
        }
        $runId = 'run-'.$targetDate.'-'.$startedAt->format('Ymd\THis');

        if (!$request->dryRun && ($errors = $this->settings->openRouterConfigurationErrors()) !== []) {
            throw new DistillTeacherException(
                DistillTeacherException::REASON_NO_COMPLIANT_PROVIDER,
                true,
                null,
                'Configuration OpenRouter incomplète : '.implode(',', $errors),
            );
        }

        $state = $this->store->load($targetDate);
        $counters = ['discovered' => 0, 'eligible' => 0, 'processed' => 0, 'skipped' => 0, 'dry_run' => 0, 'already_done' => 0, 'failed' => 0, 'exported' => 0];
        $stopReason = 'queue_empty';
        $quota = new QuotaState();
        $externalCalls = 0;
        $lastExternalCallAt = null;

        $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'run_started', [
            'status' => 'started',
            'details' => [
                'dry_run' => $request->dryRun,
                'deadline_local' => $deadline->format('Y-m-d H:i'),
                'timezone' => $this->settings->timezone(),
                'limit' => $request->limit,
            ],
        ]));

        $this->reader->assertReadOnlySession();
        [$fromUtc, $toUtc] = $this->localDayBoundsUtc($targetDate, $timezone);
        $turns = TurnReader::selectTurns($this->reader->messagesBetween($fromUtc, $toUtc), $timezone);
        $counters['discovered'] = count($turns);
        $counters['eligible'] = count(array_filter($turns, static fn (TurnCandidate $turn): bool => $turn->isEligible()));

        $processedThisRun = 0;

        foreach ($turns as $turn) {
            if (new \DateTimeImmutable('now', $timezone) >= $deadline) {
                $stopReason = 'deadline_reached';
                break;
            }
            if ($request->limit !== null && $processedThisRun >= $request->limit) {
                $stopReason = 'limit_reached';
                break;
            }

            $turnHash = $this->turnHash($targetDate, $turn);
            $existing = $state->turn($turnHash);
            if ($existing !== null && !in_array($existing['status'] ?? null, self::RETRYABLE_STATUSES, true)) {
                // Déjà traité, ou écarté définitivement : rien à faire.
                ++$counters['already_done'];
                continue;
            }
            if (($existing['status'] ?? null) === DayState::STATUS_DRY_RUN) {
                $existing = null; // une simulation ne laisse aucune trace exploitable
            }

            $ineligibility = $turn->ineligibilityReason();
            if ($ineligibility !== null) {
                ++$counters['skipped'];
                $state->putTurn($turnHash, $this->skippedEntry($turn, $ineligibility));
                $this->store->save($state);
                $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'turn_skipped', [
                    'turn_id_hash' => $turnHash,
                    'status' => 'skipped',
                    'reason_code' => $ineligibility,
                ]));
                continue;
            }

            [$prefix, $truncated] = TurnReader::buildPrefix(
                $this->reader->conversationPrefix($turn->conversationId, $turn->userMessageId, $turn->userMessageAt),
                $turn->userContent,
                self::HISTORY_MESSAGES,
            );

            $anonymized = $this->anonymizer->anonymize($prefix);
            if (!$anonymized->scanPassed) {
                ++$counters['skipped'];
                $reasonCode = 'privacy_'.(string) ($anonymized->failureReason ?? 'scan_failed');
                $state->putTurn($turnHash, $this->skippedEntry($turn, $reasonCode));
                $this->store->save($state);
                $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'turn_skipped', [
                    'turn_id_hash' => $turnHash,
                    'status' => 'skipped',
                    'reason_code' => $reasonCode,
                    'details' => [
                        'redaction_count' => $anonymized->redactionCount,
                        'redaction_types' => $anonymized->redactionTypes,
                    ],
                ]));
                continue;
            }

            // La réponse archivée part dans l'export : elle est caviardée avec
            // les mêmes détecteurs, et retirée si le scan échoue.
            $storedAnswer = $this->anonymizer->anonymize([['role' => 'assistant', 'content' => $turn->assistantContent]]);
            $originalStoredAnswer = $storedAnswer->scanPassed
                ? ($storedAnswer->messages[0]['content'] ?? null)
                : null;
            $privacy = [
                'redaction_count' => $anonymized->redactionCount + $storedAnswer->redactionCount,
                'redaction_types' => array_values(array_unique(array_merge($anonymized->redactionTypes, $storedAnswer->redactionTypes))),
                'redaction_confidence' => min($anonymized->confidence, $storedAnswer->confidence),
            ];

            if ($request->dryRun) {
                // Simulation : aucune requête réseau, ni récupération ni modèle.
                ++$counters['dry_run'];
                $state->putTurn($turnHash, array_merge($this->baseEntry($turn), [
                    'status' => DayState::STATUS_DRY_RUN,
                    'reason_code' => 'dry_run',
                    'training_messages' => $anonymized->messages,
                    'privacy' => $privacy,
                    'context' => [
                        'truncated' => $truncated,
                        'truncation_reason' => $truncated ? 'history_window' : null,
                    ],
                ]));
                $this->store->save($state);
                $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'turn_dry_run', [
                    'turn_id_hash' => $turnHash,
                    'status' => 'dry_run',
                    'details' => [
                        'redaction_count' => $anonymized->redactionCount,
                        'redaction_types' => $anonymized->redactionTypes,
                        'truncated' => $truncated,
                    ],
                ]));
                continue;
            }

            // Récupération unique : le même cliché sert aux deux modèles.
            $level = ChatMessageLevel::from($turn->level);
            try {
                $snapshot = $this->research->retrieveForPrefix($anonymized->messages, $level);
                $prompt = $this->research->synthesisMessagesForPrefix($anonymized->messages, $snapshot, $level);
            } catch (ChatMiddlewareException $e) {
                ++$counters['failed'];
                $state->putTurn($turnHash, array_merge($this->baseEntry($turn), [
                    'status' => DayState::STATUS_FAILED,
                    'reason_code' => 'retrieval_'.$e->reason,
                    'training_messages' => $anonymized->messages,
                    'privacy' => $privacy,
                ]));
                $this->store->save($state);
                $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'turn_failed', [
                    'turn_id_hash' => $turnHash,
                    'status' => 'failed',
                    'reason_code' => 'retrieval_'.$e->reason,
                ]));
                continue;
            }

            $snapshotHash = $this->snapshotHash($snapshot);
            $entry = array_merge($this->baseEntry($turn), [
                'status' => DayState::STATUS_PENDING,
                'reason_code' => null,
                'training_messages' => $anonymized->messages,
                'original_stored_answer' => $originalStoredAnswer,
                'privacy' => $privacy,
                'context' => [
                    'truncated' => $truncated,
                    'truncation_reason' => $truncated ? 'history_window' : null,
                    'estimated_tokens' => $this->estimateTokens($prompt),
                    'prompt_template_version' => 'app-synthesis-v1',
                ],
                'retrieval' => [
                    'snapshot_hash' => $snapshotHash,
                    'context_equivalence' => 'full',
                    'sources' => $this->exportedSources($snapshot['sources']),
                    'queries' => $snapshot['queries'],
                ],
                'teacher' => $existing['teacher'] ?? null,
                'local' => $existing['local'] ?? null,
            ]);

            if (($entry['teacher'] ?? null) === null) {
                try {
                    $quota = $this->checkQuota($quota, $externalCalls);
                    $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'quota_checked', [
                        'quota_used' => $quota->used,
                        'quota_limit' => $quota->limit,
                        'quota_remaining' => $quota->remaining,
                    ]));
                    if (!$quota->allowsAnotherRequest()) {
                        $stopReason = DistillTeacherException::REASON_QUOTA_EXHAUSTED;
                        $this->store->save($state);
                        break;
                    }
                    $this->throttle($lastExternalCallAt);
                    $lastExternalCallAt = microtime(true);
                    ++$externalCalls;

                    // Le modèle enseignant reçoit exactement les mêmes messages
                    // que le rejeu local : seul le fournisseur change.
                    $result = $this->teacher->complete($prompt);
                } catch (DistillTeacherException $e) {
                    ++$counters['failed'];
                    $entry['reason_code'] = $e->reason;
                    $state->putTurn($turnHash, $entry);
                    $this->store->save($state);
                    $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'turn_failed', [
                        'turn_id_hash' => $turnHash,
                        'status' => 'failed',
                        'reason_code' => $e->reason,
                        'retry_after_seconds' => $e->retryAfterSeconds,
                    ]));
                    if ($e->stopRun) {
                        $stopReason = $e->reason;
                        break;
                    }
                    continue;
                }

                $entry['teacher'] = [
                    'content' => $result->content,
                    'policy' => $this->settings->providerPolicy(),
                    'provider' => $result->provider,
                    'requested_model' => $result->requestedModel,
                    'actual_model' => $result->actualModel,
                    'request_id' => $result->requestId,
                    'latency_ms' => $result->latencyMs,
                    'prompt_tokens' => $result->promptTokens,
                    'completion_tokens' => $result->completionTokens,
                ];
                $entry['status'] = DayState::STATUS_TEACHER_SUCCEEDED;
                $state->putTurn($turnHash, $entry);
                $this->store->save($state);
                $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'turn_teacher_succeeded', [
                    'turn_id_hash' => $turnHash,
                    'status' => DayState::STATUS_TEACHER_SUCCEEDED,
                    'model' => $result->actualModel,
                    'provider' => $result->provider,
                    'latency_ms' => $result->latencyMs,
                    'prompt_tokens' => $result->promptTokens,
                    'completion_tokens' => $result->completionTokens,
                ]));
            }

            // Rejeu local : même prompt, même cliché. Un échec ici ne coûte
            // jamais un nouvel appel enseignant (résultat déjà en état).
            $replayStartedAt = microtime(true);
            try {
                $replay = $this->research->replayWithSnapshot($anonymized->messages, $snapshot, $level);
            } catch (ChatMiddlewareException $e) {
                ++$counters['failed'];
                $entry['reason_code'] = 'local_llm_'.$e->reason;
                $state->putTurn($turnHash, $entry);
                $this->store->save($state);
                $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'turn_failed', [
                    'turn_id_hash' => $turnHash,
                    'status' => 'failed',
                    'reason_code' => 'local_llm_'.$e->reason,
                ]));
                if (in_array($e->reason, [ChatMiddlewareException::REASON_BUSY, ChatMiddlewareException::REASON_UNAVAILABLE], true)) {
                    $stopReason = 'local_llm_'.$e->reason;
                    break;
                }
                continue;
            }

            $entry['local'] = [
                'content' => $replay['content'],
                'model' => $this->settings->localModelLabel(),
                'latency_ms' => (int) round((microtime(true) - $replayStartedAt) * 1000),
                'prompt_template_hash' => $this->exporter->hash($this->systemPrompt($prompt)),
                'retrieval_snapshot_hash' => $snapshotHash,
                'pipeline' => 'existing_application_pipeline',
            ];
            $entry['status'] = DayState::STATUS_COMPLETED;
            $state->putTurn($turnHash, $entry);
            $this->store->save($state);

            $export = $this->exporter->exportDay($state);
            $counters['exported'] = $export['exported'];
            ++$counters['processed'];
            ++$processedThisRun;
            $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'turn_completed', [
                'turn_id_hash' => $turnHash,
                'status' => 'completed',
                'latency_ms' => $entry['local']['latency_ms'],
                'records_exported' => $export['exported'],
            ]));
        }

        $export = $this->exporter->exportDay($state);
        $counters['exported'] = $export['exported'];
        $state->run = [
            'run_id' => $runId,
            'dry_run' => $request->dryRun,
            'started_at_utc' => $startedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'finished_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'stop_reason' => $stopReason,
            'counters' => $counters,
        ];
        $this->store->save($state);

        $this->exporter->logEvent($targetDate, $this->event($runId, $targetDate, 'run_completed', [
            'status' => 'completed',
            'records_exported' => $counters['exported'],
            'quota_used' => $quota->used,
            'quota_limit' => $quota->limit,
            'quota_remaining' => $quota->remaining,
            'details' => [
                'stop_reason' => $stopReason,
                'counters' => $counters,
                'statuses' => $state->countByStatus(),
                'dataset_path' => $this->exporter->datasetPath($targetDate),
                'log_path' => $this->exporter->logPath($targetDate),
                'rejected_records' => count($export['rejected']),
            ],
        ]));

        return [
            'run_id' => $runId,
            'target_date' => $targetDate,
            'dry_run' => $request->dryRun,
            'stop_reason' => $stopReason,
            'counters' => $counters,
            'dataset_path' => $this->exporter->datasetPath($targetDate),
            'log_path' => $this->exporter->logPath($targetDate),
            'quota' => ['used' => $quota->used, 'limit' => $quota->limit, 'remaining' => $quota->remaining],
            'rejected_records' => $export['rejected'],
        ];
    }

    /** Date cible par défaut : la plus ancienne journée incomplète, sinon hier (heure locale). */
    public function nextTargetDate(\DateTimeImmutable $now): string
    {
        $incomplete = $this->store->incompleteDays();
        if ($incomplete !== []) {
            return $incomplete[0];
        }

        return $now->modify('-1 day')->format('Y-m-d');
    }

    /** Échéance du run : heure locale de fin de fenêtre (02:00 → 04:00 par défaut). */
    public function deadline(?string $until, \DateTimeImmutable $now): \DateTimeImmutable
    {
        return $this->window()->deadline($until, $now);
    }

    /**
     * Bornes UTC de la journée locale ciblée, pour interroger la base sans
     * ambiguïté de fuseau.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public function localDayBoundsUtc(string $targetDate, \DateTimeZone $timezone): array
    {
        return $this->window()->localDayBoundsUtc($targetDate, $timezone);
    }

    private function window(): DistillWindow
    {
        return new DistillWindow($this->settings->timezone(), $this->settings->deadline());
    }

    private function turnHash(string $targetDate, TurnCandidate $turn): string
    {
        return 'hmac:'.hash('sha256', 'turn|'.$targetDate.'|'.$turn->conversationId.'|'.$turn->userMessageId);
    }

    /**
     * @param array{queries: array<int, string>, sources: array<int, array{id: int, title: string, url: string, content: string}>} $snapshot
     */
    private function snapshotHash(array $snapshot): string
    {
        return $this->exporter->hash((string) json_encode([
            'queries' => $snapshot['queries'],
            'sources' => array_map(static fn (array $source): array => [
                'url' => $source['url'],
                'title' => $source['title'],
                'sha256' => hash('sha256', $source['content']),
            ], $snapshot['sources']),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<int, array{id: int, title: string, url: string, content: string}> $sources
     *
     * @return array<int, array<string, mixed>>
     */
    private function exportedSources(array $sources): array
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $exported = [];
        foreach ($sources as $index => $source) {
            $exported[] = [
                'source_id' => 'S'.($index + 1),
                'title' => $source['title'],
                'canonical_url' => $source['url'],
                'retrieval_score' => null,
                'extracted_at_utc' => $now,
                'excerpt_sha256' => hash('sha256', $source['content']),
                'excerpt_chars' => mb_strlen($source['content']),
            ];
        }

        return $exported;
    }

    /** @return array<string, mixed> champs communs à toute entrée de tour */
    private function baseEntry(TurnCandidate $turn): array
    {
        return [
            'turn_index' => $turn->turnIndex,
            'conversation_id_hash' => $this->exporter->hash('conversation|'.$turn->conversationId),
            'level' => $turn->level,
            'source_mode' => $turn->mode,
            'user_message_at_utc' => $turn->userMessageAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'assistant_message_at_utc' => $turn->assistantMessageAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'created_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'updated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** @return array<string, mixed> entrée d'un tour écarté (jamais exporté) */
    private function skippedEntry(TurnCandidate $turn, string $reasonCode): array
    {
        return array_merge($this->baseEntry($turn), [
            'status' => str_starts_with($reasonCode, 'awaiting') ? DayState::STATUS_PENDING : DayState::STATUS_SKIPPED,
            'reason_code' => $reasonCode,
        ]);
    }

    /** @param array<int, array{role: string, content: string}> $prompt */
    private function estimateTokens(array $prompt): int
    {
        $chars = 0;
        foreach ($prompt as $message) {
            $chars += mb_strlen($message['content']);
        }

        return (int) ceil($chars / self::ESTIMATED_CHARS_PER_TOKEN);
    }

    /** @param array<int, array{role: string, content: string}> $prompt */
    private function systemPrompt(array $prompt): string
    {
        foreach ($prompt as $message) {
            if ($message['role'] === 'system') {
                return $message['content'];
            }
        }

        return self::EMPTY_PROMPT_HASH;
    }

    private function checkQuota(QuotaState $current, int $externalCalls): QuotaState
    {
        $mustRecheck = !$current->isKnown()
            || $current->remaining === null
            || $current->remaining <= 5
            || $externalCalls % $this->settings->quotaRecheckEvery() === 0;

        return $mustRecheck ? $this->teacher->fetchQuota() : $current;
    }

    /** Respecte l'intervalle minimal entre deux appels externes. */
    private function throttle(?float $lastExternalCallAt): void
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
    private function event(string $runId, string $targetDate, string $name, array $payload): array
    {
        return array_merge([
            'timestamp_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'run_id' => $runId,
            'event' => $name,
            'target_date_local' => $targetDate,
        ], $payload);
    }
}
