<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\CheckpointStore;
use App\Service\Distill\DayState;
use App\Service\Distill\DistillExporter;
use App\Service\Distill\DistillRecordValidator;
use App\Service\Distill\DistillSettings;
use PHPUnit\Framework\TestCase;

final class DistillExporterTest extends TestCase
{
    private string $root;
    private DistillExporter $exporter;
    private CheckpointStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/distill-test-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0700, true);
        $settings = new DistillSettings([
            'output_dir' => $this->root.'/output',
            'state_dir' => $this->root.'/state',
        ]);
        $this->store = new CheckpointStore($settings, $this->root);
        $this->exporter = new DistillExporter($this->store, new DistillRecordValidator(), $settings);
    }

    protected function tearDown(): void
    {
        foreach ([$this->root.'/output', $this->root.'/state', $this->root] as $path) {
            if (is_dir($path)) {
                foreach (glob($path.'/*') ?: [] as $file) {
                    is_dir($file) ? @rmdir($file) : @unlink($file);
                }
                @rmdir($path);
            }
        }
    }

    /** @return array<string, mixed> */
    private function completedTurn(string $turnHash): array
    {
        return [
            'status' => DayState::STATUS_COMPLETED,
            'turn_index' => 1,
            'conversation_id_hash' => 'hmac:conversation-1',
            'level' => 'standard',
            'source_mode' => 'local',
            'created_at_utc' => '2026-12-10T02:10:00Z',
            'user_message_at_utc' => '2026-12-09T15:40:00Z',
            'assistant_message_at_utc' => '2026-12-09T15:40:04Z',
            'training_messages' => [
                ['role' => 'system', 'content' => 'Tu réponds en français.'],
                ['role' => 'user', 'content' => 'Question anonymisée ?'],
            ],
            'original_stored_answer' => 'Réponse d\'origine.',
            'privacy' => ['redaction_count' => 2, 'redaction_types' => ['EMAIL'], 'redaction_confidence' => 0.9],
            'context' => ['truncated' => false, 'truncation_reason' => null, 'estimated_tokens' => 120, 'prompt_template_version' => 'app-synthesis-v1'],
            'retrieval' => [
                'snapshot_hash' => 'sha256:'.$turnHash,
                'context_equivalence' => 'full',
                'sources' => [['source_id' => 'S1', 'title' => 'Titre', 'canonical_url' => 'https://exemple.fr/a', 'retrieval_score' => null, 'extracted_at_utc' => '2026-12-10T02:10:00Z']],
            ],
            'teacher' => [
                'content' => 'Réponse enseignante.',
                'provider' => 'example',
                'requested_model' => 'vendor/model:free',
                'actual_model' => 'vendor/model:free',
                'request_id' => 'req-1',
                'latency_ms' => 1200,
                'prompt_tokens' => 400,
                'completion_tokens' => 40,
            ],
            'local' => [
                'content' => 'Réponse locale.',
                'model' => 'LiquidAI/LFM3-1.7B-GGUF:Q4_K_M',
                'latency_ms' => 900,
                'prompt_template_hash' => 'sha256:prompt',
                'retrieval_snapshot_hash' => 'sha256:'.$turnHash,
                'pipeline' => 'existing_application_pipeline',
            ],
        ];
    }

    public function testRecordIdIsDeterministicAndSchemaCompliant(): void
    {
        $turn = $this->completedTurn('hmac:turn-a');

        $record = $this->exporter->buildRecord('2026-12-09', 'hmac:turn-a', $turn);

        self::assertSame($record['record_id'], $this->exporter->buildRecord('2026-12-09', 'hmac:turn-a', $turn)['record_id']);
        self::assertNotSame($record['record_id'], $this->exporter->buildRecord('2026-12-08', 'hmac:turn-a', $turn)['record_id']);
        self::assertSame('unreviewed_candidate', $record['quality_status']);
        self::assertFalse($record['training_eligible']);
        self::assertTrue($record['teacher']['zdr_requested']);
        self::assertSame([], (new DistillRecordValidator())->validateRecord($record));
        self::assertStringStartsWith('sha256:', (string) $record['record_id']);
    }

    public function testValidatorRejectsMisreportedPrivacyFlags(): void
    {
        $record = $this->exporter->buildRecord('2026-12-09', 'hmac:turn-a', $this->completedTurn('hmac:turn-a'));
        $record['teacher']['zdr_requested'] = 'oui';
        $record['teacher']['distillable_filter_enforced'] = false;
        $record['training_eligible'] = true;

        $errors = (new DistillRecordValidator())->validateRecord($record);

        self::assertContains('teacher_zdr_requested_not_bool', $errors);
        self::assertContains('teacher_distillable_filter_enforced_not_true', $errors);
        self::assertContains('training_eligible_must_be_false', $errors);
    }

    public function testRelaxedPolicyIsRecordedFaithfullyAndStaysExportable(): void
    {
        $null = new DistillRecordValidator();
        $turn = $this->completedTurn('hmac:turn-a');
        $turn['teacher']['policy'] = ['data_collection' => 'allow', 'zdr' => false, 'enforce_distillable_text' => true];

        $record = $this->exporter->buildRecord('2026-12-09', 'hmac:turn-a', $turn);

        self::assertFalse($record['teacher']['data_collection_denied'], 'La collecte autorisée ne doit jamais être exportée comme refusée.');
        self::assertFalse($record['teacher']['zdr_requested']);
        self::assertTrue($record['teacher']['distillable_filter_enforced']);
        self::assertSame('data_collection=allow|zdr=false|enforce_distillable_text=true', $record['teacher']['provider_policy']);
        self::assertSame([], $null->validateRecord($record));
    }

    public function testValidatorRejectsAnUnanonymizedOrUnexpectedShape(): void
    {
        $record = $this->exporter->buildRecord('2026-12-09', 'hmac:turn-a', $this->completedTurn('hmac:turn-a'));
        $record['training_messages'] = [['role' => 'assistant', 'content' => 'fin']];
        unset($record['privacy']);

        $errors = (new DistillRecordValidator())->validateRecord($record);

        self::assertContains('missing_privacy', $errors);
        self::assertContains('training_messages_must_end_with_user', $errors);
    }

    public function testExportIsIdempotentAndDeterministic(): void
    {
        $state = new DayState('2026-12-09', [
            'hmac:turn-b' => $this->completedTurn('hmac:turn-b'),
            'hmac:turn-a' => $this->completedTurn('hmac:turn-a'),
        ]);

        $first = $this->exporter->exportDay($state);
        $firstContent = (string) file_get_contents($first['path']);
        $second = $this->exporter->exportDay($state);
        $secondContent = (string) file_get_contents($second['path']);

        self::assertSame(2, $first['exported']);
        self::assertSame($firstContent, $secondContent, 'Deux exports du même état sont identiques octet pour octet.');
        self::assertCount(2, explode("\n", trim($firstContent)), 'Aucune ligne dupliquée après reprise.');
        // Ordre stable par empreinte de tour, pas par ordre d\'insertion.
        self::assertStringContainsString('hmac:turn-a', explode("\n", $firstContent)[0]);
    }

    public function testNonConformingTurnsAreNeverWritten(): void
    {
        $broken = $this->completedTurn('hmac:turn-broken');
        unset($broken['local']['content'], $broken['teacher']['content']);
        $state = new DayState('2026-12-09', [
            'hmac:turn-ok' => $this->completedTurn('hmac:turn-ok'),
            'hmac:turn-broken' => $broken,
        ]);

        $result = $this->exporter->exportDay($state);

        self::assertSame(1, $result['exported']);
        self::assertStringEndsWith('2026-12-09.training.jsonl', $result['path']);
        self::assertCount(1, explode("\n", trim((string) file_get_contents($result['path']))));
    }

    public function testRunLogAppendsValidJsonLinesAndRejectsInvalidEvents(): void
    {
        $this->exporter->logEvent('2026-12-09', [
            'timestamp_utc' => '2026-12-10T02:00:00Z',
            'run_id' => 'run-test',
            'event' => 'run_started',
            'target_date_local' => '2026-12-09',
            'status' => 'started',
        ]);
        $this->exporter->logEvent('2026-12-09', [
            'timestamp_utc' => '2026-12-10T02:00:01Z',
            'run_id' => 'run-test',
            'event' => 'run_completed',
            'target_date_local' => '2026-12-09',
            'records_exported' => 0,
        ]);

        $lines = explode("\n", trim((string) file_get_contents($this->exporter->logPath('2026-12-09'))));
        self::assertCount(2, $lines);
        self::assertSame('run_started', json_decode($lines[0], true)['event']);

        $this->expectException(\RuntimeException::class);
        $this->exporter->logEvent('2026-12-09', ['event' => 'sans_champs_obligatoires']);
    }

    public function testStateRoundTripKeepsTurnsAndDetectsPendingWork(): void
    {
        $state = new DayState('2026-12-09');
        $state->putTurn('hmac:turn-a', ['status' => DayState::STATUS_TEACHER_SUCCEEDED, 'teacher' => ['content' => 'x']]);
        $this->store->save($state);

        $reloaded = $this->store->load('2026-12-09');

        self::assertTrue($reloaded->hasPendingWork(), 'Un résultat enseignant sans rejeu local doit être repris.');
        self::assertSame(['2026-12-09'], $this->store->incompleteDays());

        $reloaded->putTurn('hmac:turn-a', ['status' => DayState::STATUS_SKIPPED]);
        $this->store->save($reloaded);
        self::assertFalse($this->store->load('2026-12-09')->hasPendingWork());
        self::assertSame([], $this->store->incompleteDays());
    }

    public function testStateFileIsPrivate(): void
    {
        $this->store->save(new DayState('2026-12-09'));

        $file = $this->store->stateDirectory().'/2026-12-09.json';
        self::assertFileExists($file);
        self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
    }

    public function testArchivedAnswerIsNeverExportedWithoutAnonymization(): void
    {
        // Le contrat d'export n'autorise que du texte anonymisé : une réponse
        // archivée contenant une donnée personnelle ne doit pas y apparaître.
        $turn = $this->completedTurn('hmac:turn-a');
        $turn['original_stored_answer'] = null;

        $record = $this->exporter->buildRecord('2026-12-09', 'hmac:turn-a', $turn);

        self::assertNull($record['original_stored_answer']);
        self::assertSame([], (new DistillRecordValidator())->validateRecord($record));
    }
}
