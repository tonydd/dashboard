<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\CheckpointStore;
use App\Service\Distill\ContextDraftBuilder;
use App\Service\Distill\DistillExporter;
use App\Service\Distill\DistillRecordValidator;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\TeacherQuotaGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Construction du brouillon de contexte : filtrage des JSONL d'entrée, budget
 * de quota partagé, fichier écrit en context-draft-v<N>-<sha256[:12]>.md.
 */
final class ContextDraftBuilderTest extends TestCase
{
    private string $root;
    private string $inputPath;
    private string $outputDir;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/distill-context-test-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0700, true);
        $this->inputPath = $this->root.'/input.training.jsonl';
        $this->outputDir = $this->root.'/context';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/*') ?: [] as $path) {
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($this->root);
    }

    private function rrmdir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $entry) {
            is_dir($entry) ? $this->rrmdir($entry) : @unlink($entry);
        }
        @rmdir($dir);
    }

    private function settings(array $overrides = []): DistillSettings
    {
        return new DistillSettings(array_merge([
            'output_dir' => $this->root.'/unused-output',
            'state_dir' => $this->root.'/state',
            'request_interval_ms' => 0,
            'openrouter_base_url' => 'https://openrouter.test/api/v1',
            'openrouter_api_key' => 'sk-test-secret-key',
            'openrouter_model' => 'nvidia/test:free',
        ], $overrides));
    }

    /** Ligne JSONL d'un enregistrement « chat » valide pour la condensation. */
    private function record(string $answer, array $overrides = []): string
    {
        $record = array_merge([
            'origin' => 'chat',
            'schema_version' => '1.0',
            'record_id' => 'sha256:record',
            'target_date_local' => '2026-12-11',
            'training_messages' => [
                ['role' => 'system', 'content' => 'Tu réponds en français.'],
                ['role' => 'user', 'content' => 'Explique la mise en cache des préfixes.'],
            ],
            'teacher_target' => $answer,
            'privacy' => ['post_scan_passed' => true],
        ], $overrides);

        return json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private const FRENCH_ANSWER = 'Le réemploi du cache KV repose sur le plus long préfixe identique octet pour octet. La réponse est donc stable et en français, avec des règles claires.';

    private function builder(?callable $handler = null, array $overrides = []): ContextDraftBuilder
    {
        $settings = $this->settings($overrides);
        $teacher = new \App\Service\Distill\OpenRouterTeacher(
            new MockHttpClient($handler ?? function (string $method, string $url): MockResponse {
                if (str_ends_with($url, '/key')) {
                    return new MockResponse(json_encode([
                        'data' => ['free_model_daily_requests' => ['used' => 0, 'limit' => 50, 'remaining' => 40]],
                    ]));
                }

                return new MockResponse(json_encode([
                    'model' => 'nvidia/test:free',
                    'provider' => 'Nvidia',
                    'choices' => [['message' => ['role' => 'assistant', 'content' => 'Règles condensées : planifier les requêtes, citer les sources [S1]..[Sn], rédiger en français.']]],
                    'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 90],
                ]));
            }),
            $settings,
        );
        $store = new CheckpointStore($settings, $this->root);
        $exporter = new DistillExporter($store, new DistillRecordValidator(), $settings);
        $guard = new TeacherQuotaGuard($settings, $teacher, $exporter);

        return new ContextDraftBuilder($settings, $teacher, $guard, $exporter);
    }

    private function writeInput(string ...$lines): void
    {
        file_put_contents($this->inputPath, implode("\n", $lines)."\n");
    }

    public function testDryRunSelectsWithoutCallingOrWriting(): void
    {
        $this->writeInput($this->record(self::FRENCH_ANSWER), $this->record('English answer, not French at all, so filtered out by the heuristic. This is long enough.'));
        $builder = $this->builder(function (): never {
            self::fail('Aucun appel réseau en simulation.');
        });

        $summary = $builder->build([$this->inputPath], $this->outputDir, false);

        self::assertSame('dry_run', $summary['stop_reason']);
        self::assertSame(1, $summary['counters']['selected'], 'Seule la réponse française est retenue.');
        self::assertSame(1, $summary['counters']['skipped']);
        self::assertNull($summary['output_path'], 'Aucun fichier écrit sans --live.');
        self::assertFileDoesNotExist($this->outputDir);
    }

    public function testLiveWritesVersionedDraftWithSha256Header(): void
    {
        $this->writeInput($this->record(self::FRENCH_ANSWER));
        $builder = $this->builder();

        $summary = $builder->build([$this->inputPath], $this->outputDir, true);

        self::assertNotNull($summary['output_path']);
        $name = basename((string) $summary['output_path']);
        self::assertMatchesRegularExpression('/^context-draft-v1-[0-9a-f]{12}\.md$/', $name, 'Le nom suit le contrat version + empreinte courte.');
        $content = (string) file_get_contents($summary['output_path']);
        $lines = explode("\n", $content);
        // Contrat du chargeur côté home-server (context_loader.parse_context_file,
        // installé tel quel par tools/build_context.py) : deux lignes d'en-tête
        // exactes, puis le corps tel quel (le sha256 est calculé sans le newline
        // final).
        self::assertSame('<!-- context: v1 -->', $lines[0], 'La première ligne est la marque de version du contrat.');
        $body = implode("\n", array_slice($lines, 2));
        $body = preg_replace('/\n$/', '', $body);
        self::assertSame('<!-- sha256: '.hash('sha256', $body).' -->', $lines[1], 'La deuxième ligne embarque le sha256 hex complet du corps (espace après « sha256: », contrat du chargeur).');
        self::assertSame('0600', substr(sprintf('%o', fileperms((string) $summary['output_path'])), -4));
    }

    public function testSecondBuildIncrementsTheVersionAndHashesTheNewContent(): void
    {
        $this->writeInput($this->record(self::FRENCH_ANSWER));
        $builder = $this->builder();
        $builder->build([$this->inputPath], $this->outputDir, true);
        $second = $builder->build([$this->inputPath], $this->outputDir, true);

        $name = basename((string) $second['output_path']);
        self::assertMatchesRegularExpression('/^context-draft-v2-[0-9a-f]{12}\.md$/', $name);
    }

    public function testFiltersPrivacyLanguageLengthDuplicates(): void
    {
        $this->writeInput(
            $this->record(self::FRENCH_ANSWER),
            $this->record(self::FRENCH_ANSWER), // doublon
            $this->record('Court.'), // trop court
            $this->record(self::FRENCH_ANSWER, ['privacy' => ['post_scan_passed' => false]]), // scan non passé
            $this->record(self::FRENCH_ANSWER, ['language' => 'en']),
            'not json',
        );
        $builder = $this->builder();

        $summary = $builder->build([$this->inputPath], $this->outputDir, false);

        self::assertSame(1, $summary['counters']['selected']);
        self::assertSame(4, $summary['counters']['skipped']);
        self::assertSame(1, $summary['counters']['invalid_json']);
    }

    public function testSyntheticRecordsAreExcludedByDefaultAndIncludedOnDemand(): void
    {
        // Le contexte injecté se construit à partir de l'usage réel (docs/DISTILLATION.md §5.3) :
        // les tâches synthétiques du mode fill sont des données d'entraînement, pas des
        // instructions d'exploitation. Elles restent sélectionnables via $origins.
        $this->writeInput(
            $this->record(self::FRENCH_ANSWER, ['origin' => 'synthetic', 'topic' => 'recherche_web', 'seed' => 7]),
            $this->record('Autre réponse française, distincte pour passer la dédup : croiser les sources [S1] et [S2] avant de conclure, puis rédiger une synthèse claire en français.', ['origin' => 'chat']),
        );
        $builder = $this->builder();

        $summary = $builder->build([$this->inputPath], $this->outputDir, false);
        self::assertSame(1, $summary['counters']['selected']);
        self::assertSame(1, $summary['counters']['filtered_origin']);

        $withSynthetic = $builder->build([$this->inputPath], $this->outputDir, false, null, ['chat', 'synthetic']);
        self::assertSame(2, $withSynthetic['counters']['selected']);
        self::assertSame(0, $withSynthetic['counters']['skipped']);
    }

    public function testTeacherCallsCountInTheSameQuotaBudgetAndStopFailClosed(): void
    {
        $this->writeInput(...array_fill(0, 14, $this->record(self::FRENCH_ANSWER)));
        $builder = $this->builder(function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/key')) {
                return new MockResponse(json_encode([
                    'data' => ['free_model_daily_requests' => ['used' => 48, 'limit' => 50, 'remaining' => 2]],
                ]));
            }

            return new MockResponse(json_encode([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Bloc.']]],
            ]));
        });

        $summary = $builder->build([$this->inputPath], $this->outputDir, true);

        self::assertSame(0, $summary['counters']['condensed'], 'Sous la marge de sécurité, aucun appel de condensation.');
        self::assertSame('free_daily_quota_exhausted', $summary['stop_reason']);
        self::assertNull($summary['output_path']);
    }

    public function testMissingInputFileFailsFast(): void
    {
        $builder = $this->builder();

        $this->expectException(\RuntimeException::class);
        $builder->build([$this->root.'/inexistant.jsonl'], $this->outputDir, false);
    }

    /**
     * Handler MockHttpClient : répond au quota (GET /key) et capture le
     * contenu de chaque appel de condensation (POST /chat/completions).
     *
     * @param array<int, array<string, mixed>> $out
     *
     * @return callable(string, string, ?array): MockResponse
     */
    private function capturingTeacherHandler(array &$calls): callable
    {
        return function (string $method, string $url, ?array $options) use (&$calls): MockResponse {
            if (str_ends_with($url, '/key')) {
                return new MockResponse(json_encode([
                    'data' => ['free_model_daily_requests' => ['used' => 0, 'limit' => 50, 'remaining' => 40]],
                ]));
            }

            // Symfony normalise l'option « json » en corps encodé avant l'appel.
            $payload = is_array($options['json'] ?? null) ? $options['json'] : [];
            if ($payload === [] && is_string($options['body'] ?? null)) {
                $payload = (array) json_decode((string) $options['body'], true);
            }
            $calls[] = [
                'messages' => $payload['messages'] ?? [],
                'url' => $url,
            ];

            return new MockResponse(json_encode([
                'model' => 'nvidia/test:free',
                'provider' => 'Nvidia',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Bloc permanent complété, en français, avec les règles du jour.']]],
                'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 90],
            ]));
        };
    }

    private const BASE_BODY = "BLOC PERMANENT DÉJÀ EN SERVICE\n\n- planifier les requêtes\n- citer les sources [S1]..[Sn]\n- rédiger en français";

    public function testWithBaseTeacherReceivesCompletionPromptWithBaseAndTokenCeiling(): void
    {
        $this->writeInput($this->record(self::FRENCH_ANSWER));
        $calls = [];
        $builder = $this->builder($this->capturingTeacherHandler($calls));

        $summary = $builder->build([$this->inputPath], $this->outputDir, true, null, ['chat'], self::BASE_BODY);

        self::assertCount(1, $calls, 'Une seule condensation quand une base est fournie.');
        $messages = $calls[0]['messages'];
        self::assertSame(['role', 'content'], array_keys($messages[0]));
        self::assertStringStartsWith('Tu complètes un bloc d\'instructions permanent déjà en service', $messages[0]['content'], 'Le system est la consigne « complète », pas « produit ».');
        $user = (string) $messages[1]['content'];
        self::assertStringStartsWith('BLOC ACTUEL À COMPLÉTER (à conserver et enrichir) :', $user, 'Le message user commence par la base.');
        self::assertStringContainsString(self::BASE_BODY, $user, 'La base est transmise telle quelle.');
        self::assertStringContainsString('EXEMPLES (question puis bonne réponse) :', $user);
        self::assertStringContainsString('Reste sous 6000 jetons.', $user, 'Le TASK rappelle le plafond de jetons (context_draft_max_tokens par défaut).');
    }

    public function testWithBasePerformsASingleCondensationEvenWithMoreThanTwelveRecords(): void
    {
        // Réponses distinctes et deux sujets : la sélection déduplique par empreinte
        // de réponse et plafonne à 12 enregistrements PAR SUJET.
        $records = [];
        for ($index = 1; $index <= 14; ++$index) {
            $records[] = $this->record(self::FRENCH_ANSWER.' Variante '.$index.'.', ['topic' => 0 === $index % 2 ? 'topic_pair' : 'topic_impair']);
        }
        $this->writeInput(...$records);
        $calls = [];
        $builder = $this->builder($this->capturingTeacherHandler($calls));

        $summary = $builder->build([$this->inputPath], $this->outputDir, true, null, ['chat'], self::BASE_BODY);

        self::assertSame(14, $summary['counters']['selected']);
        self::assertSame(1, $summary['counters']['condensed'], 'Une seule condensation, sur les 12 premiers enregistrements.');
        self::assertCount(1, $calls, 'Un seul appel teacher /chat/completions avec une base.');
        self::assertStringContainsString('/chat/completions', $calls[0]['url']);
    }

    public function testWithBaseWrittenDraftStillFollowsContractHeaderAndSha256(): void
    {
        $this->writeInput($this->record(self::FRENCH_ANSWER));
        $calls = [];
        $builder = $this->builder($this->capturingTeacherHandler($calls));

        $summary = $builder->build([$this->inputPath], $this->outputDir, true, null, ['chat'], self::BASE_BODY);

        self::assertNotNull($summary['output_path']);
        $name = basename((string) $summary['output_path']);
        self::assertMatchesRegularExpression('/^context-draft-v1-[0-9a-f]{12}\.md$/', $name, 'Le brouillon garde le contrat version + empreinte courte.');
        $content = (string) file_get_contents($summary['output_path']);
        $lines = explode("\n", $content);
        self::assertSame('<!-- context: v1 -->', $lines[0]);
        $body = implode("\n", array_slice($lines, 2));
        $body = preg_replace('/\n$/', '', $body);
        self::assertSame('<!-- sha256: '.hash('sha256', $body).' -->', $lines[1]);
    }

    public function testWithBaseSummaryExposesSha256AndCharsOfTheBase(): void
    {
        $this->writeInput($this->record(self::FRENCH_ANSWER));
        $calls = [];
        $builder = $this->builder($this->capturingTeacherHandler($calls));

        $summary = $builder->build([$this->inputPath], $this->outputDir, true, null, ['chat'], self::BASE_BODY);

        self::assertSame(hash('sha256', self::BASE_BODY), $summary['base']['sha256']);
        self::assertSame(mb_strlen(self::BASE_BODY), $summary['base']['chars']);
    }

    public function testWithoutBaseSummaryBaseIsNull(): void
    {
        $this->writeInput($this->record(self::FRENCH_ANSWER));
        $builder = $this->builder();

        $summary = $builder->build([$this->inputPath], $this->outputDir, false);

        self::assertNull($summary['base'], 'Sans base, le résumé expose base = null.');
    }

    public function testWhitespaceOnlyBaseIsIgnoredAndBehavesLikeNoBase(): void
    {
        $this->writeInput($this->record(self::FRENCH_ANSWER));
        $builder = $this->builder();

        $summary = $builder->build([$this->inputPath], $this->outputDir, false, null, ['chat'], "  \n\t ");

        self::assertNull($summary['base'], 'Une base faite d\'espaces est normalisée en null.');
        self::assertSame('dry_run', $summary['stop_reason'], 'Le comportement reste celui du mode sans base (aucun appel, simulation).');
        self::assertNull($summary['output_path'], 'Aucun fichier écrit en simulation.');
    }
}
