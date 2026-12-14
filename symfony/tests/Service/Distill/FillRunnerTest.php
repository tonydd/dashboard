<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\CheckpointStore;
use App\Service\Distill\DistillExporter;
use App\Service\Distill\DistillRecordValidator;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\FillRunner;
use App\Service\Distill\ImportedTaskLoader;
use App\Service\Distill\TeacherQuotaGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Boucle du mode « fill » : tâches synthétiques, gouvernance du quota (marge,
 * plafond journalier, pas de double paiement), export et reprise.
 */
final class FillRunnerTest extends TestCase
{
    private string $root;
    private int $httpCalls;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/distill-fill-test-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0700, true);
        $this->httpCalls = 0;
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
            'output_dir' => $this->root.'/output',
            'state_dir' => $this->root.'/state',
            'request_interval_ms' => 0,
            'openrouter_base_url' => 'https://openrouter.test/api/v1',
            'openrouter_api_key' => 'sk-test-secret-key',
            'openrouter_model' => 'nvidia/test:free',
        ], $overrides));
    }

    private function client(?callable $handler = null, ?int $remaining = 40): object
    {
        $self = $this;

        return new MockHttpClient($handler ?? function (string $method, string $url) use ($self, &$remaining): MockResponse {
            ++$self->httpCalls;
            if (str_ends_with($url, '/key')) {
                return new MockResponse(json_encode([
                    'data' => ['free_model_daily_requests' => ['used' => 0, 'limit' => 50, 'remaining' => $remaining]],
                ]));
            }

            return new MockResponse(json_encode([
                'id' => 'gen-x',
                'model' => 'nvidia/test:free',
                'provider' => 'Nvidia',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Réponse synthétique du modèle enseignant.']]],
                'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 20],
            ]));
        });
    }

    private function runner(?callable $handler = null, array $overrides = [], ?int $remaining = 40): FillRunner
    {
        $settings = $this->settings($overrides);
        $teacher = new \App\Service\Distill\OpenRouterTeacher($this->client($handler, $remaining), $settings);
        $store = new CheckpointStore($settings, $this->root);
        $exporter = new DistillExporter($store, new DistillRecordValidator(), $settings);
        $guard = new TeacherQuotaGuard($settings, $teacher, $exporter);

        return new FillRunner($settings, new \App\Service\Distill\SyntheticTaskGenerator(), $teacher, $guard, $store, $exporter, new ImportedTaskLoader());
    }

    /** Écrit un fichier JSONL de tâches manuelles et renvoie son chemin. */
    private function writeInputFile(string $name, string $content): string
    {
        $path = $this->root.'/'.$name;
        file_put_contents($path, $content);

        return $path;
    }

    /** Une tâche manuelle valide, sous forme de ligne JSONL. */
    private function manualLine(?string $topic = 'manuel_test', ?int $seed = 12): string
    {
        return json_encode([
            'topic' => $topic,
            'seed' => $seed,
            'messages' => [
                ['role' => 'system', 'content' => 'Tu es un assistant écrit à la main pour le test.'],
                ['role' => 'user', 'content' => 'Question manuelle de test ?'],
            ],
        ], JSON_UNESCAPED_UNICODE)."\n";
    }

    public function testDryRunPerformsNoNetworkCallAndLeavesNothingFinal(): void
    {
        $this->httpCalls = 0;
        $runner = $this->runner(function (): never {
            self::fail('Aucun appel réseau en simulation.');
        }, ['fill_max_per_day' => 4]);

        $summary = $runner->run(false, null, 4);

        self::assertSame(0, $this->httpCalls, 'La simulation ne doit effectuer aucun appel.');
        self::assertSame('tasks_exhausted', $summary['stop_reason']);
        self::assertSame(4, $summary['counters']['dry_run']);
        self::assertSame(0, $summary['counters']['requested']);
        self::assertSame(0, $summary['counters']['exported']);
    }

    public function testLiveRunExportsSyntheticRecordsAndHonoursDailyCap(): void
    {
        $this->httpCalls = 0;
        $runner = $this->runner(null, ['fill_max_per_day' => 3]);

        $summary = $runner->run(true, null, null);

        // 3 appels complétions + 3 lectures de quota (une par appel).
        self::assertSame(6, $this->httpCalls, 'Le quota est relu avant CHAQUE appel.');
        self::assertSame(3, $summary['counters']['succeeded']);
        self::assertSame(3, $summary['counters']['exported']);
        self::assertSame('tasks_exhausted', $summary['stop_reason']);

        $lines = explode("\n", trim((string) file_get_contents($this->root.'/output/'.date('Y-m-d').'.training.jsonl')));
        foreach ($lines as $line) {
            $record = json_decode($line, true);
            self::assertSame('synthetic', $record['origin']);
            self::assertSame('synthetic_no_replay', $record['local_replay']['pipeline']);
            self::assertSame('', $record['local_replay_answer'], 'Aucun rejeu local en mode fill.');
            self::assertArrayHasKey('topic', $record);
            self::assertArrayHasKey('seed', $record);
        }
    }

    public function testSecondRunNeverPaysForAlreadyAnsweredTasks(): void
    {
        $this->httpCalls = 0;
        $runner = $this->runner(null, ['fill_max_per_day' => 3]);
        $runner->run(true, null, null);
        $first = $this->httpCalls;

        $summary = $runner->run(true, null, null);

        self::assertSame($first, $this->httpCalls, 'Aucun nouvel appel : les tâches déjà payées ne sont jamais rejouées.');
        self::assertSame(3, $summary['counters']['already_done']);
        self::assertSame(0, $summary['counters']['requested']);
    }

    public function testStopsWhenRemainingFallsToTheSafetyMargin(): void
    {
        $this->httpCalls = 0;
        $runner = $this->runner(null, ['fill_max_per_day' => 10], 5);

        $summary = $runner->run(true, null, 10);

        self::assertSame(0, $this->httpCalls - 1, 'Aucun appel de complétion après la lecture du quota sous la marge.');
        self::assertSame('free_daily_quota_exhausted', $summary['stop_reason']);
        self::assertSame(0, $summary['counters']['requested']);
    }

    public function testHttp429IsFailClosedAndLeavesTheTaskRetriable(): void
    {
        $runner = $this->runner(function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/key')) {
                return new MockResponse(json_encode([
                    'data' => ['free_model_daily_requests' => ['used' => 0, 'limit' => 50, 'remaining' => 40]],
                ]));
            }

            return new MockResponse('{}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '30']]);
        });

        $summary = $runner->run(true, null, 3);

        self::assertSame('rate_limited_429', $summary['stop_reason']);
        self::assertSame(0, $summary['counters']['succeeded']);
        // Aucune tâche n'est figée : la reprise pourra la retenter.
        $state = (new CheckpointStore($this->settings(), $this->root))->load(date('Y-m-d'));
        foreach ($state->turns as $entry) {
            self::assertNotSame('completed', $entry['status']);
        }
    }

    public function testIncompleteOpenRouterConfigurationStopsBeforeAnyCall(): void
    {
        $this->httpCalls = 0;
        $runner = $this->runner(function (): never {
            self::fail('Aucun appel réseau sans configuration complète.');
        }, ['openrouter_api_key' => '']);

        $this->expectException(\App\Exception\DistillTeacherException::class);
        $runner->run(true, null, 3);
    }

    public function testDryRunWithImportedTasksPlansThemFirstAndCallsNothing(): void
    {
        $this->httpCalls = 0;
        $input = $this->writeInputFile('manuel.jsonl', $this->manualLine('manuel_dry_run', 7));
        $runner = $this->runner(function (): never {
            self::fail('Aucun appel réseau en simulation, même avec des tâches importées.');
        }, ['fill_max_per_day' => 4]);

        $summary = $runner->run(false, null, 2, null, [$input]);

        self::assertSame(0, $this->httpCalls, 'La simulation n\'appelle jamais le réseau.');
        self::assertSame(1, $summary['counters']['imported']);
        // 1 tâche importée + 2 tâches générées (max = 2) = 3 tâches planifiées.
        self::assertSame(3, $summary['counters']['planned'], 'Les tâches importées comptent dans le plan avec les générées.');
        self::assertSame(3, $summary['counters']['dry_run']);
        self::assertSame(0, $summary['counters']['requested']);
        self::assertSame(0, $summary['counters']['exported']);
    }

    public function testLiveRunPaysAndExportsImportedTaskFirst(): void
    {
        $this->httpCalls = 0;
        $completions = [];
        $input = $this->writeInputFile('manuel.jsonl', $this->manualLine('manuel_recherche_premier', 33));
        $handler = function (string $method, string $url, array $options = []) use (&$completions): MockResponse {
            ++$this->httpCalls;
            if (str_ends_with($url, '/key')) {
                return new MockResponse(json_encode([
                    'data' => ['free_model_daily_requests' => ['used' => 0, 'limit' => 50, 'remaining' => 40]],
                ]));
            }
            if (str_ends_with($url, '/chat/completions')) {
                $payload = $options['json'] ?? json_decode((string) ($options['body'] ?? ''), true);
                $completions[] = $payload;
            }

            return new MockResponse(json_encode([
                'id' => 'gen-x',
                'model' => 'nvidia/test:free',
                'provider' => 'Nvidia',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Réponse du modèle enseignant.']]],
                'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 20],
            ]));
        };
        $runner = $this->runner($handler, ['fill_max_per_day' => 3]);

        $summary = $runner->run(true, null, null, null, [$input]);

        // La tâche importée passe avant les générées : c'est elle qui est payée
        // en premier et qui consomme le premier appel du plafond journalier.
        self::assertNotSame([], $completions, 'Au moins un appel de complétion doit avoir eu lieu.');
        $first = $completions[0];
        self::assertSame('system', $first['messages'][0]['role']);
        self::assertSame('Tu es un assistant écrit à la main pour le test.', $first['messages'][0]['content'], 'La première complétion embarque le system de la tâche importée.');
        self::assertSame('Question manuelle de test ?', $first['messages'][1]['content']);

        // L'export est trié par empreinte de tour (DistillExporter::exportDay(),
        // ksort) : l'ordre des lignes n'est pas l'ordre d'exécution et dépend de
        // la date cible embarquée dans l'empreinte. La tâche importée est donc
        // retrouvée par son topic, au lieu d'être supposée en première ligne
        // (l'antériorité d'exécution est déjà vérifiée par $completions[0]).
        $records = array_map(
            static fn (string $line): array => json_decode($line, true),
            explode("\n", trim((string) file_get_contents($this->root.'/output/'.date('Y-m-d').'.training.jsonl'))),
        );
        $imported = array_values(array_filter($records, static fn (array $record): bool => 'manuel_recherche_premier' === ($record['topic'] ?? null)));
        self::assertCount(1, $imported, 'La tâche importée est exportée sous son propre topic.');
        self::assertSame('synthetic', $imported[0]['origin']);
        self::assertSame(1, $summary['counters']['imported']);
        self::assertSame(4, $summary['counters']['planned'], '1 importée + 3 générées (plafond journalier = 3).');
        self::assertSame(3, $summary['counters']['requested'], 'La tâche importée consomme le même quota que les synthétiques.');
    }

    public function testInvalidImportedFileFailsClosedBeforeAnyHttpCall(): void
    {
        $this->httpCalls = 0;
        $input = $this->writeInputFile('casse.jsonl', '{pas du json}'."\n");
        $runner = $this->runner(function (): never {
            self::fail('Aucun appel réseau avec un fichier de tâches invalide.');
        });

        try {
            $runner->run(true, null, null, null, [$input]);
            self::fail('Un fichier importé invalide doit lever \InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('JSON invalide', $e->getMessage());
        }

        self::assertSame(0, $this->httpCalls, 'Aucun appel HTTP : le fichier est validé avant tout appel externe.');
    }
}
