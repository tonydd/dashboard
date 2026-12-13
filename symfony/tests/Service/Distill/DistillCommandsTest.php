<?php

namespace App\Tests\Service\Distill;

use App\Command\DistillContextBuildCommand;
use App\Command\DistillFillCommand;
use App\Service\Distill\ContextDraftBuilder;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\FillRunner;
use App\Service\Distill\InstalledContextReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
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

    private function contextCommand(ContextDraftBuilder $builder, array $settings = [], ?InstalledContextReader $reader = null): DistillContextBuildCommand
    {
        $reader ??= new InstalledContextReader(
            new MockHttpClient(fn (): MockResponse => new MockResponse(json_encode(['enabled' => false]))),
            'https://middleware.test',
            'jeton-de-test-non-secret',
        );

        return new DistillContextBuildCommand($builder, new DistillSettings($settings), $reader);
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

    /** Double du ContextDraftBuilder : renvoie un résumé minimal, sans réseau, et capture la base reçue. */
    private function fakeContextBuilder(array $summary): ContextDraftBuilder
    {
        return new class($summary) extends ContextDraftBuilder {
            public array $capturedBase = ['provided' => false, 'body' => null];

            public function __construct(private readonly array $fakeSummary)
            {
            }

            public function build(array $inputPaths, string $outputDirectory, bool $live, ?string $until = null, array $origins = ['chat'], ?string $baseBody = null): array
            {
                $this->capturedBase = ['provided' => $baseBody !== null, 'body' => $baseBody];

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

            public function build(array $inputPaths, string $outputDirectory, bool $live, ?string $until = null, array $origins = ['chat'], ?string $baseBody = null): array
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
            'run_id' => 'cb-x', 'live' => false, 'origins' => ['chat'], 'base' => null, 'stop_reason' => 'dry_run',
            'counters' => ['lines' => 4, 'invalid_json' => 0, 'filtered_origin' => 0, 'skipped' => 1, 'selected' => 3, 'dry_run' => 1, 'condensed' => 0],
            'quota' => [], 'output_path' => null,
        ];
        $command = $this->contextCommand($this->fakeContextBuilder($summary), []);

        $exit = $command->run(new ArrayInput(['--input' => 'a.jsonl', '--output' => '/tmp/c']), $out = new BufferedOutput());

        self::assertSame(0, $exit);
        self::assertStringContainsString('simulation', $out->fetch());
    }

    /** Résumé minimal avec base complétée, rendu par le builder. */
    private function baseSummary(string $sha, int $chars): array
    {
        return [
            'run_id' => 'cb-base', 'live' => false, 'origins' => ['chat'],
            'base' => ['sha256' => $sha, 'chars' => $chars], 'stop_reason' => 'dry_run',
            'counters' => ['lines' => 1, 'invalid_json' => 0, 'filtered_origin' => 0, 'skipped' => 0, 'selected' => 1, 'dry_run' => 1, 'condensed' => 0],
            'quota' => [], 'output_path' => null,
        ];
    }

    private function middlewareReader(?array $installed, array &$requests = []): InstalledContextReader
    {
        return new InstalledContextReader(
            new MockHttpClient(function (string $method, string $url, array $options) use ($installed, &$requests): MockResponse {
                $requests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? []];
                if ($installed === null) {
                    return new MockResponse('{"enabled":false}');
                }

                return new MockResponse(json_encode($installed));
            }),
            'https://middleware.test',
            'jeton-de-test-non-secret',
        );
    }

    public function testContextBuildBaseMiddlewarePassesInstalledBodyToBuilderAndShowsBaseLine(): void
    {
        $body = "Bloc permanent en service.\n\n- citer les sources [S1]..[Sn]";
        $summary = $this->baseSummary('deadbeefcafe', mb_strlen($body));
        $builder = $this->fakeContextBuilder($summary);
        $requests = [];
        $reader = $this->middlewareReader([
            'enabled' => true, 'valid' => true, 'body' => $body, 'sha256' => 'deadbeefcafe', 'tokens' => 42,
        ], $requests);
        $command = $this->contextCommand($builder, [], $reader);

        $exit = $command->run(new ArrayInput(['--input' => 'a.jsonl', '--output' => '/tmp/c', '--base' => 'middleware']), $out = new BufferedOutput());

        self::assertSame(0, $exit);
        self::assertTrue($builder->capturedBase['provided'], 'Le corps du lecteur est transmis au builder comme base.');
        self::assertSame($body, $builder->capturedBase['body']);
        self::assertCount(1, $requests, 'Un seul GET /context est effectué.');
        self::assertSame('https://middleware.test/context', $requests[0]['url']);
        $output = $out->fetch();
        self::assertStringContainsString('Base complétée', $output);
    }

    public function testContextBuildBaseMiddlewareValueIsCaseInsensitive(): void
    {
        $body = 'Bloc permanent en service.';
        $summary = $this->baseSummary('deadbeefcafe', mb_strlen($body));
        $builder = $this->fakeContextBuilder($summary);
        $reader = $this->middlewareReader([
            'enabled' => true, 'valid' => true, 'body' => $body, 'sha256' => 'deadbeefcafe', 'tokens' => 42,
        ]);
        $command = $this->contextCommand($builder, [], $reader);

        $exit = $command->run(new ArrayInput(['--input' => 'a.jsonl', '--output' => '/tmp/c', '--base' => 'Middleware']), $out = new BufferedOutput());

        self::assertSame(0, $exit);
        self::assertTrue($builder->capturedBase['provided']);
    }

    public function testContextBuildBaseMiddlewareFailsClosedWhenReaderReturnsNull(): void
    {
        $summary = $this->baseSummary('x', 1);
        $builder = $this->fakeContextBuilder($summary);
        $reader = $this->middlewareReader(null);
        $command = $this->contextCommand($builder, [], $reader);

        $exit = $command->run(new ArrayInput(['--input' => 'a.jsonl', '--output' => '/tmp/c', '--base' => 'middleware']), $out = new BufferedOutput());

        self::assertSame(1, $exit, 'Brouillon illisible : échec fail-closed, code 1.');
        self::assertFalse($builder->capturedBase['provided'], 'Le builder ne doit pas être appelé.');
        self::assertStringContainsString('Contexte installé illisible (GET /context du middleware)', $out->fetch());
    }

    public function testContextBuildBaseFileStripsContractHeaderBeforePassingToBuilder(): void
    {
        $summary = $this->baseSummary('deadbeefcafe', 44);
        $builder = $this->fakeContextBuilder($summary);
        $path = sys_get_temp_dir().'/distill-commands-test-base.md';
        file_put_contents($path, "<!-- context: v1 -->\n<!-- sha256: abc123 -->\nBloc installé dont le corps seul doit repartir au builder.\n");
        try {
            $command = $this->contextCommand($builder, []);

            $exit = $command->run(new ArrayInput(['--input' => 'a.jsonl', '--output' => '/tmp/c', '--base' => $path]), $out = new BufferedOutput());

            self::assertSame(0, $exit);
            self::assertTrue($builder->capturedBase['provided']);
            self::assertSame('Bloc installé dont le corps seul doit repartir au builder.', $builder->capturedBase['body'], 'Les deux lignes <!-- context/sha256 --> sont retirées avant le builder.');
            $output = $out->fetch();
            self::assertStringContainsString('Base complétée', $output);
        } finally {
            @unlink($path);
        }
    }

    public function testContextBuildBaseFileMissingIsRejectedWithInvalid(): void
    {
        $builder = $this->fakeContextBuilder($this->baseSummary('x', 1));
        $command = $this->contextCommand($builder, []);

        $exit = $command->run(new ArrayInput(['--input' => 'a.jsonl', '--output' => '/tmp/c', '--base' => '/inexistant/bloc.md']), $out = new BufferedOutput());

        self::assertSame(Command::INVALID, $exit, 'Fichier --base absent : code 2.');
        self::assertStringContainsString('fichier illisible', $out->fetch());
        self::assertFalse($builder->capturedBase['provided']);
    }
}
