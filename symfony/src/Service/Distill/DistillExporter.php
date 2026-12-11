<?php

namespace App\Service\Distill;

/**
 * Écriture du jeu de candidats et du journal d'exécution.
 *
 * Le JSONL est régénéré en entier à partir de l'état du jour, dans un fichier
 * temporaire synchronisé puis renommé : une interruption ne peut pas laisser une
 * ligne partielle ni de doublon, quel que soit le nombre de reprises.
 * Le journal d'exécution est en JSON Lines et ne contient jamais de prompt, de
 * réponse, d'URL avec paramètres ni de secret.
 */
final class DistillExporter
{
    public const SCHEMA_VERSION = '1.0';

    public function __construct(
        private readonly CheckpointStore $store,
        private readonly DistillRecordValidator $validator,
        private readonly DistillSettings $settings,
    ) {
    }

    /** Identifiant déterministe : même tour, même identifiant, quel que soit le run. */
    public function recordId(string $targetDate, string $turnHash): string
    {
        return 'sha256:'.hash('sha256', self::SCHEMA_VERSION.'|'.$targetDate.'|'.$turnHash);
    }

    /** Empreinte d'un message, utilisée pour les identifiants pseudonymes et les hashes de prompt. */
    public function hash(string $value): string
    {
        return 'sha256:'.hash('sha256', $value);
    }

    /**
     * Enregistrement candidat d'un tour, au format du contrat d'export.
     *
     * @param array<string, mixed> $turn entrée d'état d'un tour
     *
     * @return array<string, mixed>
     */
    public function buildRecord(string $targetDate, string $turnHash, array $turn): array
    {
        $retrieval = is_array($turn['retrieval'] ?? null) ? $turn['retrieval'] : [];
        $teacher = is_array($turn['teacher'] ?? null) ? $turn['teacher'] : [];
        $local = is_array($turn['local'] ?? null) ? $turn['local'] : [];
        $privacy = is_array($turn['privacy'] ?? null) ? $turn['privacy'] : [];
        $context = is_array($turn['context'] ?? null) ? $turn['context'] : [];
        // Politique de fournisseur réellement appliquée lors de l'appel, à
        // défaut la configuration courante. L'export ne peut pas prétendre à une
        // politique plus stricte que celle qui a produit la réponse.
        $policy = is_array($teacher['policy'] ?? null) ? $teacher['policy'] : $this->settings->providerPolicy();
        $dataCollection = (string) ($policy['data_collection'] ?? 'deny');
        $zdr = ($policy['zdr'] ?? true) === true;
        $distillable = ($policy['enforce_distillable_text'] ?? true) === true;
        // Origine de l'enregistrement : « chat » (tour du Minichat, défaut des
        // enregistrements antérieurs) ou « synthetic » (mode « fill »), avec le
        // sujet et la graine déterministe du générateur de tâches.
        $origin = (string) ($turn['origin'] ?? 'chat');
        $originFields = $origin === 'synthetic' ? [
            'topic' => (string) ($turn['topic'] ?? ''),
            'seed' => (int) ($turn['seed'] ?? 0),
        ] : [];

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'origin' => $origin,
            ...$originFields,
            'record_id' => $this->recordId($targetDate, $turnHash),
            'target_date_local' => $targetDate,
            'conversation_id_hash' => (string) ($turn['conversation_id_hash'] ?? ''),
            'turn_id_hash' => $turnHash,
            'turn_index' => (int) ($turn['turn_index'] ?? 0),
            'created_at_utc' => (string) ($turn['created_at_utc'] ?? gmdate('Y-m-d\TH:i:s\Z')),
            'user_message_at_utc' => (string) ($turn['user_message_at_utc'] ?? ''),
            'assistant_message_at_utc' => $turn['assistant_message_at_utc'] ?? null,
            'training_messages' => is_array($turn['training_messages'] ?? null) ? $turn['training_messages'] : [],
            'teacher_target' => (string) ($teacher['content'] ?? ''),
            'local_replay_answer' => (string) ($local['content'] ?? ''),
            'original_stored_answer' => $turn['original_stored_answer'] ?? null,
            'retrieval' => [
                'snapshot_hash' => (string) ($retrieval['snapshot_hash'] ?? ''),
                'context_equivalence' => (string) ($retrieval['context_equivalence'] ?? 'full'),
                'sources' => is_array($retrieval['sources'] ?? null) ? $retrieval['sources'] : [],
            ],
            'teacher' => [
                'provider' => $teacher['provider'] ?? null,
                'requested_model' => (string) ($teacher['requested_model'] ?? ''),
                'actual_model' => $teacher['actual_model'] ?? null,
                'request_id' => $teacher['request_id'] ?? null,
                'distillable_filter_enforced' => $distillable,
                'zdr_requested' => $zdr,
                'data_collection_denied' => $dataCollection === 'deny',
                'provider_policy' => sprintf('data_collection=%s|zdr=%s|enforce_distillable_text=%s', $dataCollection, $zdr ? 'true' : 'false', $distillable ? 'true' : 'false'),
                'latency_ms' => (int) ($teacher['latency_ms'] ?? 0),
                'prompt_tokens' => $teacher['prompt_tokens'] ?? null,
                'completion_tokens' => $teacher['completion_tokens'] ?? null,
            ],
            'local_replay' => [
                'model' => (string) ($local['model'] ?? $this->settings->localModelLabel()),
                'latency_ms' => (int) ($local['latency_ms'] ?? 0),
                // « synthetic_no_replay » pour les tâches du mode fill
                // (aucun rejeu local), sinon le pipeline applicatif existant.
                'pipeline' => (string) ($local['pipeline'] ?? ($origin === 'synthetic' ? 'synthetic_no_replay' : 'existing_application_pipeline')),
                'prompt_template_hash' => $local['prompt_template_hash'] ?? null,
                'retrieval_snapshot_hash' => $local['retrieval_snapshot_hash'] ?? null,
                'source_level' => $turn['level'] ?? null,
                'source_mode' => $turn['source_mode'] ?? null,
            ],
            'context' => [
                'equivalence' => (string) ($retrieval['context_equivalence'] ?? 'full'),
                'truncated' => (bool) ($context['truncated'] ?? false),
                'truncation_reason' => $context['truncation_reason'] ?? null,
                'estimated_tokens' => $context['estimated_tokens'] ?? null,
                'prompt_template_version' => $context['prompt_template_version'] ?? null,
            ],
            'privacy' => [
                'anonymized' => true,
                'post_scan_passed' => true,
                'redaction_count' => (int) ($privacy['redaction_count'] ?? 0),
                'redaction_types' => is_array($privacy['redaction_types'] ?? null) ? $privacy['redaction_types'] : [],
                'redaction_confidence' => $privacy['redaction_confidence'] ?? null,
            ],
            'comparison' => [
                'local_strengths' => [],
                'local_gaps' => [],
                'teacher_gaps' => [],
                'notes' => ['Candidat non relu : aucune vérité terrain établie.'],
            ],
            'quality_status' => 'unreviewed_candidate',
            'training_eligible' => false,
        ];
    }

    /**
     * Régénère le JSONL du jour. Les enregistrements non conformes sont
     * écartés (jamais écrits) et signalés dans le journal.
     *
     * @return array{path: string, exported: int, rejected: array<int, string>}
     */
    public function exportDay(DayState $state): array
    {
        $records = [];
        $rejected = [];
        // Tours « chat » aboutis + tâches synthétiques du mode « fill » : les
        // deux familles partagent le même schéma et le même JSONL.
        foreach ($state->exportableTurns() + $state->exportableSyntheticTurns() as $turnHash => $turn) {
            $record = $this->buildRecord($state->targetDate, (string) $turnHash, $turn);
            $errors = $this->validator->validateRecord($record);
            if ($errors !== []) {
                $rejected[] = (string) $turnHash.':'.implode(',', $errors);
                continue;
            }
            $records[(string) $turnHash] = $record;
        }

        // Ordre stable (empreinte du tour) : deux exports successifs du même état
        // produisent un fichier identique, octet pour octet.
        ksort($records);
        $lines = [];
        foreach ($records as $turnHash => $record) {
            $encoded = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                $rejected[] = $turnHash.':encoding_failed';
                continue;
            }
            $lines[] = $encoded;
        }

        $path = $this->store->outputDirectory().'/'.$state->targetDate.'.training.jsonl';
        $this->writeAtomically($path, $lines === [] ? '' : implode("\n", $lines)."\n");

        return ['path' => $path, 'exported' => count($lines), 'rejected' => $rejected];
    }

    /** Journal d'exécution : une ligne JSON par événement. */
    public function logEvent(string $targetDate, array $event): void
    {
        $errors = $this->validator->validateEvent($event);
        if ($errors !== []) {
            throw new \RuntimeException('Événement de journal non conforme : '.implode(',', $errors));
        }
        $path = $this->logPath($targetDate);
        $encoded = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new \RuntimeException('Encodage d\'événement de journal impossible.');
        }
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Création du répertoire de sortie impossible.');
        }
        file_put_contents($path, $encoded."\n", FILE_APPEND | LOCK_EX);
        @chmod($path, 0600);
    }

    public function logPath(string $targetDate): string
    {
        return $this->store->outputDirectory().'/'.$targetDate.'.run.log';
    }

    public function datasetPath(string $targetDate): string
    {
        return $this->store->outputDirectory().'/'.$targetDate.'.training.jsonl';
    }

    private function writeAtomically(string $path, string $contents): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Création du répertoire de sortie impossible.');
        }
        $temporary = $path.'.tmp-'.bin2hex(random_bytes(6));
        $handle = fopen($temporary, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Écriture du jeu de données impossible.');
        }
        try {
            fwrite($handle, $contents);
            fflush($handle);
            if (function_exists('fsync')) {
                fsync($handle);
            }
        } finally {
            fclose($handle);
        }
        @chmod($temporary, 0600);
        if (!rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('Remplacement atomique du jeu de données impossible.');
        }
    }
}
