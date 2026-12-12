<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\CheckpointStore;
use App\Service\Distill\ContextDraftBuilder;
use App\Service\Distill\DistillExporter;
use App\Service\Distill\DistillRecordValidator;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\OpenRouterTeacher;
use App\Service\Distill\TeacherQuotaGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Filtrage par origine du constructeur de brouillon de contexte : seuls les
 * enregistrements dont l'origine est demandée participent à la condensation.
 * Un enregistrement sans champ origin vaut « chat ». Le filtrage par origine
 * s'applique AVANT le plafond par sujet.
 */
final class ContextDraftBuilderOriginTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/distill-origin-build-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            } else {
                foreach (glob($file.'/*') ?: [] as $nested) {
                    @unlink($nested);
                }
                @rmdir($file);
            }
        }
        @rmdir($this->root);
    }

    /**
     * Constructeur réel avec un client HTTP factice : en simulation (sans
     * --live) aucun appel externe n'a lieu, donc le double n'est jamais
     * sollicité ; il échoue bruyamment sinon.
     */
    private function builder(): ContextDraftBuilder
    {
        $settings = new DistillSettings([
            'output_dir' => $this->root.'/output',
            'state_dir' => $this->root.'/state',
        ]);
        $httpClient = new class implements HttpClientInterface {
            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                throw new \LogicException('Aucun appel réseau attendu : le filtrage par origine se teste en simulation.');
            }

            public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
            {
                throw new \LogicException('Aucun appel réseau attendu : le filtrage par origine se teste en simulation.');
            }

            public function withOptions(array $options): static
            {
                return $this;
            }
        };
        $teacher = new OpenRouterTeacher($httpClient, $settings);
        $exporter = new DistillExporter(new CheckpointStore($settings, $this->root), new DistillRecordValidator(), $settings);

        return new ContextDraftBuilder($settings, $teacher, new TeacherQuotaGuard($settings, $teacher, $exporter), $exporter);
    }

    /**
     * Enregistrement exportable (scan de contrôle passé, réponse enseignante
     * française de longueur acceptable), avec une réponse unique pour éviter
     * la déduplication par empreinte.
     */
    private function exportableRecord(?string $origin, ?string $topic = null): array
    {
        static $sequence = 0;
        ++$sequence;
        $answer = 'Réponse enseignante numéro '.$sequence.', rédigée en français pour le test du filtrage par origine. '
            .'Elle traverse la longueur minimale exigée et mentionne que le croisement des sources est essentiel pour '
            .'une bonne synthèse dans les extraits fournis, avec des citations explicites.';

        return array_filter([
            'origin' => $origin,
            'topic' => $topic,
            'teacher_target' => $answer,
            'training_messages' => [
                ['role' => 'user', 'content' => 'Question de test '.$sequence.' ?'],
            ],
            'privacy' => ['post_scan_passed' => true],
        ], static fn ($value): bool => $value !== null);
    }

    /** @param array<int, array<string, mixed>> $records */
    private function writeJsonl(string $name, array $records): string
    {
        $path = $this->root.'/'.$name;
        $lines = array_map(static fn (array $record): string => json_encode($record, JSON_UNESCAPED_UNICODE), $records);
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    public function testFiltreParOrigineParDefautNeRetientQueLesChat(): void
    {
        $input = $this->writeJsonl('mixte.jsonl', [
            $this->exportableRecord('chat'),
            $this->exportableRecord('synthetic'),
            $this->exportableRecord('chat'),
            $this->exportableRecord('synthetic'),
            $this->exportableRecord('synthetic'),
        ]);

        $summary = $this->builder()->build([$input], $this->root.'/output', false);

        self::assertSame(['chat'], $summary['origins'], 'Sans --origin, seule l\'origine chat est retenue.');
        self::assertSame(2, $summary['counters']['selected'], 'Seuls les enregistrements chat sont sélectionnés.');
        self::assertSame(3, $summary['counters']['filtered_origin'], 'Les synthetic écartés sont comptés dans filtered_origin.');
    }

    public function testEnregistrementSansChampOriginEstTraiteCommeChat(): void
    {
        $input = $this->writeJsonl('sans-origin.jsonl', [
            $this->exportableRecord(null),
            $this->exportableRecord('synthetic'),
        ]);

        $summary = $this->builder()->build([$input], $this->root.'/output', false);

        self::assertSame(1, $summary['counters']['selected'], 'L\'enregistrement sans champ origin est retenu comme chat.');
        self::assertSame(1, $summary['counters']['filtered_origin'], 'Seul le synthetic explicite est écarté.');
    }

    public function testOriginesChatEtSyntheticRetiennentLesDeux(): void
    {
        $input = $this->writeJsonl('deux-origines.jsonl', [
            $this->exportableRecord('chat'),
            $this->exportableRecord('synthetic'),
        ]);

        $summary = $this->builder()->build([$input], $this->root.'/output', false, null, ['chat', 'synthetic']);

        self::assertSame(['chat', 'synthetic'], $summary['origins']);
        self::assertSame(2, $summary['counters']['selected']);
        self::assertSame(0, $summary['counters']['filtered_origin']);
    }

    public function testOrigineSyntheticSeuleNeRetientQueLesSynthetic(): void
    {
        $input = $this->writeJsonl('synthetic-seul.jsonl', [
            $this->exportableRecord('chat'),
            $this->exportableRecord('synthetic'),
            $this->exportableRecord('synthetic'),
        ]);

        $summary = $this->builder()->build([$input], $this->root.'/output', false, null, ['synthetic']);

        self::assertSame(['synthetic'], $summary['origins']);
        self::assertSame(2, $summary['counters']['selected']);
        self::assertSame(1, $summary['counters']['filtered_origin']);
    }

    public function testFiltrageOrigineAppliqueAvantLePlafondParSujet(): void
    {
        $records = [];
        for ($i = 0; $i < 12; ++$i) {
            $records[] = $this->exportableRecord('chat', 'croisement_sources');
        }
        for ($i = 0; $i < 12; ++$i) {
            $records[] = $this->exportableRecord('synthetic', 'croisement_sources');
        }
        $input = $this->writeJsonl('plafond.jsonl', $records);

        $summary = $this->builder()->build([$input], $this->root.'/output', false, null, ['chat']);

        self::assertSame(12, $summary['counters']['selected'], 'Les 12 chat du sujet sont retenus malgré le plafond de 12.');
        self::assertSame(12, $summary['counters']['filtered_origin'], 'Les synthetic écartés par l\'origine ne consomment pas le plafond.');
        self::assertSame(0, $summary['counters']['skipped']);
    }
}
