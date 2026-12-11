<?php

namespace App\Service\Distill;

/**
 * Contrôle de conformité des enregistrements exportés au contrat du paquet de
 * spécification (schémas JSON `training-record` et `run-event`, version 1.0).
 *
 * L'application n'embarque pas de bibliothèque JSON Schema : les contraintes
 * utiles (champs requis, types, constantes de politique) sont vérifiées ici,
 * sans dépendance nouvelle, pour qu'un enregistrement non conforme ne soit
 * jamais écrit dans le JSONL.
 */
final class DistillRecordValidator
{
    private const RECORD_REQUIRED = [
        'schema_version', 'record_id', 'target_date_local', 'conversation_id_hash',
        'turn_id_hash', 'created_at_utc', 'training_messages', 'teacher_target',
        'local_replay_answer', 'retrieval', 'teacher', 'local_replay',
        'context', 'privacy', 'quality_status', 'training_eligible',
    ];

    private const EVENT_REQUIRED = ['timestamp_utc', 'run_id', 'event', 'target_date_local'];

    /**
     * @param array<string, mixed> $record
     *
     * @return array<int, string> erreurs constatées, vide si conforme
     */
    public function validateRecord(array $record): array
    {
        $errors = [];
        foreach (self::RECORD_REQUIRED as $field) {
            if (!array_key_exists($field, $record)) {
                $errors[] = 'missing_'.$field;
            }
        }
        $errors = array_merge($errors, $this->validateRecordConstants($record));
        $errors = array_merge($errors, $this->validateRecordShapes($record));
        $errors = array_merge($errors, $this->validateOrigin($record));

        return $errors;
    }

    /**
     * Origine de l'enregistrement : « chat » (run nocturne, défaut des
     * enregistrements antérieurs) ou « synthetic » (mode « fill », avec son
     * sujet et sa graine déterministe).
     *
     * @param array<string, mixed> $record
     *
     * @return array<int, string>
     */
    private function validateOrigin(array $record): array
    {
        $errors = [];
        $origin = $record['origin'] ?? 'chat';
        if (!in_array($origin, ['chat', 'synthetic'], true)) {
            $errors[] = 'origin_invalid';

            return $errors;
        }
        if ($origin === 'synthetic') {
            if (!is_string($record['topic'] ?? null) || ((string) $record['topic']) === '') {
                $errors[] = 'synthetic_topic_missing';
            }
            if (!is_int($record['seed'] ?? null)) {
                $errors[] = 'synthetic_seed_invalid';
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<int, string>
     */
    public function validateEvent(array $event): array
    {
        $errors = [];
        foreach (self::EVENT_REQUIRED as $field) {
            if (!array_key_exists($field, $event)) {
                $errors[] = 'missing_'.$field;
            }
        }
        foreach ($event as $field => $value) {
            if (in_array($field, ['timestamp_utc', 'run_id', 'event', 'target_date_local', 'turn_id_hash', 'status', 'reason_code', 'model', 'provider'], true) && $value !== null && !is_string($value)) {
                $errors[] = 'type_'.$field;
            }
            if (in_array($field, ['latency_ms', 'prompt_tokens', 'completion_tokens', 'quota_used', 'quota_limit', 'quota_remaining', 'retry_after_seconds', 'records_exported'], true) && $value !== null && !is_int($value)) {
                $errors[] = 'type_'.$field;
            }
        }

        return $errors;
    }

    /** @param array<string, mixed> $record */
    private function validateRecordConstants(array $record): array
    {
        $errors = [];
        if (($record['schema_version'] ?? null) !== '1.0') {
            $errors[] = 'schema_version_not_1_0';
        }
        if (($record['quality_status'] ?? null) !== 'unreviewed_candidate') {
            $errors[] = 'quality_status_not_unreviewed_candidate';
        }
        if (($record['training_eligible'] ?? null) !== false) {
            $errors[] = 'training_eligible_must_be_false';
        }
        $teacher = is_array($record['teacher'] ?? null) ? $record['teacher'] : [];
        // Le filtrage de distillabilité reste obligatoire : sans lui l'export
        // n'aurait pas de base légale. Les deux autres drapeaux enregistrent la
        // politique réellement envoyée et doivent donc être de vrais booléens.
        if (($teacher['distillable_filter_enforced'] ?? null) !== true) {
            $errors[] = 'teacher_distillable_filter_enforced_not_true';
        }
        foreach (['zdr_requested', 'data_collection_denied'] as $flag) {
            if (!is_bool($teacher[$flag] ?? null)) {
                $errors[] = 'teacher_'.$flag.'_not_bool';
            }
        }
        $localReplay = is_array($record['local_replay'] ?? null) ? $record['local_replay'] : [];
        // Le mode « fill » (tâches synthétiques) ne rejoue pas localement : le
        // pipeline est alors « synthetic_no_replay » ; les enregistrements « chat »
        // conservent le pipeline applicatif existant.
        $expectedPipeline = ($record['origin'] ?? 'chat') === 'synthetic' ? 'synthetic_no_replay' : 'existing_application_pipeline';
        if (($localReplay['pipeline'] ?? null) !== $expectedPipeline) {
            $errors[] = 'local_replay_pipeline_invalid';
        }
        $privacy = is_array($record['privacy'] ?? null) ? $record['privacy'] : [];
        if (($privacy['anonymized'] ?? null) !== true || ($privacy['post_scan_passed'] ?? null) !== true) {
            $errors[] = 'privacy_flags_not_true';
        }

        return $errors;
    }

    /** @param array<string, mixed> $record */
    private function validateRecordShapes(array $record): array
    {
        $errors = [];
        if (!is_string($record['record_id'] ?? null) || mb_strlen((string) $record['record_id']) < 8) {
            $errors[] = 'record_id_invalid';
        }
        if (!is_string($record['target_date_local'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $record['target_date_local'])) {
            $errors[] = 'target_date_local_invalid';
        }
        $messages = $record['training_messages'] ?? null;
        if (!is_array($messages) || $messages === []) {
            $errors[] = 'training_messages_empty';
        } else {
            foreach ($messages as $message) {
                if (!is_array($message) || !in_array($message['role'] ?? null, ['system', 'user', 'assistant'], true) || !is_string($message['content'] ?? null)) {
                    $errors[] = 'training_messages_invalid';
                    break;
                }
            }
            $last = $messages[array_key_last($messages)];
            if (is_array($last) && ($last['role'] ?? null) !== 'user') {
                $errors[] = 'training_messages_must_end_with_user';
            }
        }
        foreach (['teacher_target', 'local_replay_answer'] as $field) {
            if (!is_string($record[$field] ?? null)) {
                $errors[] = 'type_'.$field;
            }
        }
        $retrieval = $record['retrieval'] ?? null;
        if (!is_array($retrieval) || !is_string($retrieval['snapshot_hash'] ?? null) || !is_array($retrieval['sources'] ?? null)) {
            $errors[] = 'retrieval_invalid';
        } elseif (!in_array($retrieval['context_equivalence'] ?? null, ['full', 'partial', 'none'], true)) {
            $errors[] = 'context_equivalence_invalid';
        }
        $context = $record['context'] ?? null;
        if (!is_array($context) || !is_bool($context['truncated'] ?? null)) {
            $errors[] = 'context_invalid';
        }

        return $errors;
    }
}
