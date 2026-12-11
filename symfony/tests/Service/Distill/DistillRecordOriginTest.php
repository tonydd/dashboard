<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\CheckpointStore;
use App\Service\Distill\DistillExporter;
use App\Service\Distill\DistillRecordValidator;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\TeacherQuotaGuard;
use PHPUnit\Framework\TestCase;

/**
 * Extension du contrat d'export : champ origin (« chat » / « synthetic ») avec
 * topic et graine pour le mode « fill », pipeline « synthetic_no_replay ».
 */
final class DistillRecordOriginTest extends TestCase
{
    private DistillExporter $exporter;
    private CheckpointStore $store;
    private DistillSettings $settings;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/distill-origin-test-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0700, true);
        $this->settings = new DistillSettings([
            'output_dir' => $this->root.'/output',
            'state_dir' => $this->root.'/state',
        ]);
        $this->store = new CheckpointStore($this->settings, $this->root);
        $this->exporter = new DistillExporter($this->store, new DistillRecordValidator(), $this->settings);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/output/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->root.'/state/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root.'/output');
        @rmdir($this->root.'/state');
        @rmdir($this->root);
    }

    private function syntheticTurn(string $turnHash): array
    {
        return [
            'origin' => 'synthetic',
            'topic' => 'croisement_sources',
            'seed' => 42,
            'status' => 'completed',
            'created_at_utc' => '2026-12-12T02:30:00Z',
            'training_messages' => [
                ['role' => 'system', 'content' => 'Tu croises plusieurs extraits de sources.'],
                ['role' => 'user', 'content' => 'Croise les extraits suivants.'],
            ],
            'teacher' => [
                'content' => 'Réponse synthétique enseignante, assez longue pour être exportable.',
                'provider' => 'Nvidia',
                'requested_model' => 'nvidia/nemotron-3-ultra-550b-a55b:free',
                'actual_model' => 'nvidia/nemotron-3-ultra-550b-a55b:free',
                'request_id' => 'req-syn',
                'latency_ms' => 800,
                'prompt_tokens' => 100,
                'completion_tokens' => 30,
            ],
            'local' => [
                'content' => '',
                'model' => 'LiquidAI/LFM3-1.7B-GGUF:Q4_K_M',
                'latency_ms' => 0,
                'pipeline' => 'synthetic_no_replay',
            ],
            'privacy' => ['anonymized' => true, 'post_scan_passed' => true, 'redaction_count' => 0, 'redaction_types' => []],
            'retrieval' => ['snapshot_hash' => '', 'context_equivalence' => 'none', 'sources' => []],
            'context' => ['truncated' => false],
        ];
    }

    private function chatTurn(string $turnHash): array
    {
        return [
            'status' => 'completed',
            'turn_index' => 1,
            'conversation_id_hash' => 'hmac:c1',
            'created_at_utc' => '2026-12-12T02:10:00Z',
            'user_message_at_utc' => '2026-12-11T21:00:00Z',
            'training_messages' => [
                ['role' => 'system', 'content' => 'System.'],
                ['role' => 'user', 'content' => 'Question ?'],
            ],
            'teacher' => [
                'content' => 'Réponse enseignante pour un tour de chat, assez longue.',
                'provider' => 'Nvidia',
                'requested_model' => 'nvidia/nemotron-3-ultra-550b-a55b:free',
                'actual_model' => 'nvidia/nemotron-3-ultra-550b-a55b:free',
                'request_id' => 'req-chat',
                'latency_ms' => 900,
                'prompt_tokens' => 120,
                'completion_tokens' => 40,
            ],
            'local' => [
                'content' => 'Réponse locale.',
                'model' => 'LiquidAI/LFM3-1.7B-GGUF:Q4_K_M',
                'latency_ms' => 700,
                'pipeline' => 'existing_application_pipeline',
            ],
            'privacy' => ['anonymized' => true, 'post_scan_passed' => true, 'redaction_count' => 0, 'redaction_types' => []],
            'retrieval' => ['snapshot_hash' => 'sha256:x', 'context_equivalence' => 'full', 'sources' => []],
            'context' => ['truncated' => false],
        ];
    }

    public function testSyntheticRecordCarriesOriginTopicSeedAndValidates(): void
    {
        $validator = new DistillRecordValidator();

        $record = $this->exporter->buildRecord('2026-12-12', 'fill:abc', $this->syntheticTurn('fill:abc'));

        self::assertSame('synthetic', $record['origin']);
        self::assertSame('croisement_sources', $record['topic']);
        self::assertSame(42, $record['seed']);
        self::assertSame([], $validator->validateRecord($record), 'Un enregistrement synthétique complet est conforme.');
    }

    public function testChatRecordDefaultsToOriginChatAndValidates(): void
    {
        $validator = new DistillRecordValidator();

        $record = $this->exporter->buildRecord('2026-12-12', 'hmac:a', $this->chatTurn('hmac:a'));

        self::assertSame('chat', $record['origin']);
        self::assertArrayNotHasKey('topic', $record, 'Un enregistrement « chat » ne porte pas de sujet synthétique.');
        self::assertArrayNotHasKey('seed', $record);
        self::assertSame([], $validator->validateRecord($record));
    }

    public function testValidatorRejectsInvalidOrigins(): void
    {
        $validator = new DistillRecordValidator();

        $record = $this->exporter->buildRecord('2026-12-12', 'fill:abc', $this->syntheticTurn('fill:abc'));
        $record['origin'] = 'import';
        self::assertContains('origin_invalid', $validator->validateRecord($record));

        $record = $this->exporter->buildRecord('2026-12-12', 'fill:abc', $this->syntheticTurn('fill:abc'));
        unset($record['seed']);
        self::assertContains('synthetic_seed_invalid', $validator->validateRecord($record));

        $record = $this->exporter->buildRecord('2026-12-12', 'fill:abc', $this->syntheticTurn('fill:abc'));
        $record['topic'] = '';
        self::assertContains('synthetic_topic_missing', $validator->validateRecord($record));
    }

    public function testChatPipelineIsNotAcceptedOnSyntheticRecordAndViceVersa(): void
    {
        $validator = new DistillRecordValidator();

        $record = $this->exporter->buildRecord('2026-12-12', 'fill:abc', $this->syntheticTurn('fill:abc'));
        $record['local_replay']['pipeline'] = 'existing_application_pipeline';
        self::assertContains('local_replay_pipeline_invalid', $validator->validateRecord($record), 'Un enregistrement synthétique sans rejeu local ne peut pas se déclarer rejeté par le pipeline applicatif.');

        $record = $this->exporter->buildRecord('2026-12-12', 'hmac:a', $this->chatTurn('hmac:a'));
        $record['local_replay']['pipeline'] = 'synthetic_no_replay';
        self::assertContains('local_replay_pipeline_invalid', $validator->validateRecord($record));
    }

    public function testExportDayWritesBothChatAndSyntheticRecordsAtomically(): void
    {
        $state = new \App\Service\Distill\DayState('2026-12-12', [
            'hmac:a' => $this->chatTurn('hmac:a'),
            'fill:abc' => $this->syntheticTurn('fill:abc'),
        ]);

        $result = $this->exporter->exportDay($state);

        self::assertSame(2, $result['exported'], 'Le JSONL contient à la fois les tours chat et les tâches synthétiques.');
        $lines = explode("\n", trim((string) file_get_contents($result['path'])));
        $origins = array_map(static fn (string $line): string => (string) json_decode($line, true)['origin'], $lines);
        sort($origins);
        self::assertSame(['chat', 'synthetic'], $origins);
    }
}
