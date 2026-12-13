<?php

namespace App\Tests\Service\Distill;

use App\Command\DistillContextBuildCommand;
use App\Command\DistillFillCommand;
use App\Service\Distill\ContextDraftBuilder;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\FillRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Gardes de sécurité des commandes fill et context:build : --live exige les
 * variables d'environnement dédiées, les options sont validées, la simulation
 * n'appelle rien.
 */
final class DistillCommandsTest extends TestCase
{
    private function fillCommand(FillRunner $runner, array $settings = []): DistillFillCommand
    {
        return new DistillFillCommand($runner, new DistillSettings($settings));
    }

    private function contextCommand(ContextDraftBuilder $builder, array $settings = []): DistillContextBuildCommand
    {
        return new DistillContextBuildCommand($builder, new DistillSettings($settings));
    }

    /** Double du FillRunner : renvoie un résumé minimal, sans réseau, et capture les chemins --input reçus. */
    private function fakeFillRunner(array $summary): FillRunner
    {
        return new class($summary) extends FillRunner {
            public array $capturedInputPaths = [];

            public function __construct(private readonly array $fakeSummary)
            {
                // Construction sans dépendances : le test ne doit jamais
                // déclencher d'appel réel.
            }

            public function run(bool $live, ?string $until = null, ?int $max = null, ?string $targetDate = null, array $inputPaths = []): array
            {
                $this->capturedInputPaths = $inputPaths;

                return $this->fakeSummary;
            }
        };
    }

    /** Double du ContextDraftBuilder : renvoie un résumé minimal, sans réseau. */
    private function fakeContextBuilder(array $summary): ContextDraftBuilder
    {
        return new class($summary) extends ContextDraftBuilder {
            public function __construct(private readonly array $fakeSummary)
            {
            }

            public function build(array $inputPaths, string $outputDirectory, bool $live, ?string $until = null, array $origins = ['chat']): array
            {
                return $this->fakeSummary;
            }
        };
    }

    public function testFillLiveRequiresDistillFillEnabled(): void
    {
        $command = $this->fillCommand($this->fakeFillRunner([]), ['fill_enabled' => false]);

        $exit = $command->run(new ArrayInput(['--live' => true]), $out = new BufferedOutput());

        self::assertSame(1, $exit);
        self::assertStringContainsString('DISTILL_FILL_ENABLED', $out->fetch());
    }

    public function testFillDryRunSucceedsWithoutNetworkAndShowsPlan(): void
    {
        $summary = [
            'run_id' => 'fill-x', 'live' => false, 'stop_reason' => 'tasks_exhausted',
            'counters' => ['planned' => 3, 'imported' => 0, 'requested' => 0, 'succeeded' => 0, 'already_done' => 0, 'dry_run' => 3, 'failed' => 0, 'exported' => 0],
            'quota' => [], 'dataset_path' => '/tmp/x.jsonl', 'log_path' => '/tmp/x.log', 'rejected_records' => [],
        ];
        $command = $this->fillCommand($this->fakeFillRunner($summary), ['fill_enabled' => false]);

        $exit = $command->run(new ArrayInput(['--max' => '3']), $out = new BufferedOutput());

        self::assertSame(0, $exit);
        self::assertStringContainsString('simulation', $out->fetch());
    }

    public function testFillPassesInputPathsToRunnerAndShowsImportedCount(): void
    {
        $path = sys_get_temp_dir().'/distill-commands-test-manuel.jsonl';
        file_put_contents($path, '{"topic":"manuel_test","seed":1,"messages":[{"role":"system","content":"s"},{"role":"user","content":"u"}]}'."\n");
        $summary = [
            'run_id' => 'fill-x', 'live' => false, 'stop_reason' => 'tasks_exhausted',
            'counters' => ['planned' => 2, 'imported' => 1, 'requested' => 0, 'succeeded' => 0, 'already_done' => 0, 'dry_run' => 2, 'failed' => 0, 'exported' => 0],
            'quota' => [], 'dataset_path' => '/tmp/x.jsonl', 'log_path' => '/tmp/x.log', 'rejected_records' => [],
        ];
        $runner = $this->fakeFillRunner($summary);
        $command = $this->fillCommand($runner, ['fill_enabled' => false]);

        $exit = $command->run(new ArrayInput(['--input' => [$path]]), $out = new BufferedOutput());

        self::assertSame(0, $exit);
        self::assertSame([$path], $runner->capturedInputPaths, 'Le chemin --input est transmis tel quel au runner.');
        $output = $out->fetch();
        self::assertStringContainsString('Tâches écrites à la main', $output);
        self::assertStringContainsString('1', $output);
        unlink($path);
    }

    public function testFillRejectsInvalidInputFileWithCommandInvalid(): void
    {
        // Double qui lève exactement comme ImportedTaskLoader sur un fichier fautif.
        $runner = new class extends FillRunner {
            public function __construct()
            {
            }

            public function run(bool $live, ?string $until = null, ?int $max = null, ?string $targetDate = null, array $inputPaths = []): array
            {
                throw new \InvalidArgumentException('Fichier de tâches illisible : /tmp/manuel-casse.jsonl');
            }
        };
        $command = $this->fillCommand($runner, ['fill_enabled' => false]);

        $exit = $command->run(new ArrayInput(['--input' => ['/tmp/manuel-casse.jsonl']]), $out = new BufferedOutput());

        self::assertSame(Command::INVALID, $exit);
        $output = $out->fetch();
        self::assertStringContainsString('Tâche écrite à la main refusée', $output);
        // SymfonyStyle replie le message : on vérifie les deux fragments.
        self::assertStringContainsString('Fichier de tâches illisible :', $output);
        self::assertStringContainsString('/tmp/manuel-casse.jsonl', $output);
    }

    public function testFillRejectsInvalidOptions(): void
    {
        $command = $this->fillCommand($this->fakeFillRunner([]), ['fill_enabled' => false]);
        self::assertSame(2, $command->run(new ArrayInput(['--until' => '25h00']), new BufferedOutput()));
        self::assertSame(2, $command->run(new ArrayInput(['--max' => '-2']), new BufferedOutput()));
        self::assertSame(2, $command->run(new ArrayInput(['--date' => 'demain']), new BufferedOutput()));
    }

    public function testContextBuildWithoutInputOptionIsRejected(): void
    {
        $command = $this->contextCommand($this->fakeContextBuilder([]), []);

        $exit = $command->run(new ArrayInput([]), $out = new BufferedOutput());

        self::assertSame(2, $exit);
        self::assertStringContainsString('--input', $out->fetch());
    }

    public function testContextBuildLiveRequiresDistillEnabled(): void
    {
        $command = $this->contextCommand($this->fakeContextBuilder([]), ['enabled' => false]);

        $exit = $command->run(new ArrayInput(['--input' => 'a.jsonl', '--output' => '/tmp/c', '--live' => true]), $out = new BufferedOutput());

        self::assertSame(1, $exit);
        self::assertStringContainsString('DISTILL_ENABLED', $out->fetch());
    }

    public function testContextBuildRejectsUnknownOriginWithoutCallingBuilder(): void
    {
        // Le double échoue le test s'il était appelé : la valeur --origin
        // inconnue doit être rejetée avant tout appel au builder (et sans
        // --live, donc sans réseau ni écriture).
        $builder = new class extends ContextDraftBuilder {
            public function __construct()
            {
            }

            public function build(array $inputPaths, string $outputDirectory, bool $live, ?string $until = null, array $origins = ['chat']): array
            {
                throw new \LogicException('Le builder ne doit pas être appelé avec une valeur --origin inconnue.');
            }
        };
        $command = $this->contextCommand($builder, []);

        $exit = $command->run(
            new ArrayInput(['--input' => 'a.jsonl', '--output' => '/tmp/c', '--origin' => 'valeurInconnue']),
            $out = new BufferedOutput()
        );

        self::assertSame(2, $exit);
        self::assertStringContainsString('--origin', $out->fetch());
    }

    public function testContextBuildDryRunShowsSelectionWithoutWriting(): void
    {
        $summary = [
            'run_id' => 'cb-x', 'live' => false, 'origins' => ['chat'], 'stop_reason' => 'dry_run',
            'counters' => ['lines' => 4, 'invalid_json' => 0, 'filtered_origin' => 0, 'skipped' => 1, 'selected' => 3, 'dry_run' => 1, 'condensed' => 0],
            'quota' => [], 'output_path' => null,
        ];
        $command = $this->contextCommand($this->fakeContextBuilder($summary), []);

        $exit = $command->run(new ArrayInput(['--input' => 'a.jsonl', '--output' => '/tmp/c']), $out = new BufferedOutput());

        self::assertSame(0, $exit);
        self::assertStringContainsString('simulation', $out->fetch());
    }
}
