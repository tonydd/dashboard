<?php

namespace App\Command;

use App\Exception\DistillTeacherException;
use App\Service\Distill\ContextDraftBuilder;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\InstalledContextReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Construction d'un brouillon de contexte injectable, condensé par le modèle
 * enseignant à partir de JSONL de distillation filtrés.
 *
 *   app:distill:context:build --input=var/distill/output/2026-12-10.training.jsonl --output=var/distill/context
 *   app:distill:context:build --input=... --output=... --live
 *   app:distill:context:build --input=... --output=... --live --base=middleware
 *
 * --base fournit au modèle le bloc de contexte DÉJÀ EN SERVICE (le middleware le
 * sert sur GET /context, ou un fichier markdown) : le teacher le complète au lieu
 * de le reconstruire. Si le bloc en service n'est pas lisible, rien n'est produit
 * (fail-closed) : un brouillon de remplacement écraserait le bloc installé.
 *
 * Sans --live, la sélection est affichée mais aucun appel n'est effectué et
 * aucun fichier n'est écrit. Avec --live, les appels comptent dans le même
 * budget de quota que les autres modes et exigent DISTILL_ENABLED=true.
 */
#[AsCommand(
    name: 'app:distill:context:build',
    description: 'Fait produire par le modèle enseignant un brouillon de contexte injectable (JSONL filtrés en entrée).',
)]
final class DistillContextBuildCommand extends Command
{
    public function __construct(
        private readonly ContextDraftBuilder $builder,
        private readonly DistillSettings $settings,
        private readonly InstalledContextReader $installedContext,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('input', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Fichier(s) JSONL d\'entrée (répéter l\'option ou séparer par des virgules)')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Répertoire du brouillon de contexte')
            ->addOption('live', null, InputOption::VALUE_NONE, 'Appels réels au modèle enseignant (sinon simulation)')
            ->addOption('origin', null, InputOption::VALUE_REQUIRED, 'Origine(s) retenue(s) : chat, synthetic ou chat,synthetic (défaut : chat)', 'chat')
            ->addOption('base', null, InputOption::VALUE_REQUIRED, 'Bloc en service à compléter : "middleware" (GET /context) ou chemin d\'un fichier markdown ; défaut : reconstruction depuis zéro');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $live = (bool) $input->getOption('live');
        if ($live && !$this->settings->enabled()) {
            $io->error('Exécution réelle refusée : DISTILL_ENABLED n\'est pas à true.');

            return Command::FAILURE;
        }

        /** @var array<int, string> $inputs */
        $inputs = [];
        foreach ((array) $input->getOption('input') as $path) {
            foreach (explode(',', (string) $path) as $part) {
                if (trim($part) !== '') {
                    $inputs[] = trim($part);
                }
            }
        }
        if ($inputs === []) {
            $io->error('--input est requis : au moins un fichier JSONL.');

            return Command::INVALID;
        }
        $outputDirectory = $input->getOption('output');
        if ($outputDirectory === null || trim((string) $outputDirectory) === '') {
            $io->error('--output est requis : répertoire du brouillon.');

            return Command::INVALID;
        }
        $outputDirectory = (string) $outputDirectory;

        $allowedOrigins = ['chat', 'synthetic'];
        $origins = [];
        foreach (explode(',', (string) $input->getOption('origin')) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!in_array($part, $allowedOrigins, true)) {
                $io->error(sprintf('Valeur --origin inconnue : "%s" (valeurs autorisées : %s).', $part, implode(', ', $allowedOrigins)));

                return Command::INVALID;
            }
            if (!in_array($part, $origins, true)) {
                $origins[] = $part;
            }
        }
        if ($origins === []) {
            $io->error('--origin ne peut pas être vide.');

            return Command::INVALID;
        }

        $baseBody = null;
        $base = $input->getOption('base');
        if ($base !== null && trim((string) $base) !== '') {
            $base = trim((string) $base);
            if (strtolower($base) === 'middleware') {
                $installed = $this->installedContext->fetch();
                if ($installed === null) {
                    $io->error('Contexte installé illisible (GET /context du middleware) : aucun brouillon produit, le bloc en service reste intact.');

                    return Command::FAILURE;
                }
                $baseBody = $installed['body'];
            } else {
                if (!is_file($base) || !is_readable($base)) {
                    $io->error('--base : fichier illisible : '.$base);

                    return Command::INVALID;
                }
                $baseBody = self::stripContractHeader((string) file_get_contents($base));
                if (trim($baseBody) === '') {
                    $io->error('--base : bloc vide après retrait de l\'en-tête de contrat : '.$base);

                    return Command::INVALID;
                }
            }
        }

        try {
            $summary = $this->builder->build($inputs, $outputDirectory, $live, null, $origins, $baseBody);
        } catch (DistillTeacherException $e) {
            $io->error('Arrêt fail-closed : '.$e->reason.($e->retryAfterSeconds !== null ? ' (Retry-After '.$e->retryAfterSeconds.' s)' : ''));

            return Command::FAILURE;
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->table(['Indicateur', 'Valeur'], [
            ['Run', (string) $summary['run_id']],
            ['Mode', $summary['live'] ? 'réel' : 'simulation (aucun appel, aucun fichier)'],
            ['Origine(s) retenue(s)', implode(', ', $summary['origins'])],
            ['Base complétée', $summary['base'] === null ? 'aucune (reconstruction depuis zéro)' : sprintf('sha256 %s (%d car.)', substr((string) $summary['base']['sha256'], 0, 12), (int) $summary['base']['chars'])],
            ['Motif d\'arrêt', (string) $summary['stop_reason']],
            ['Lignes lues', (string) $summary['counters']['lines']],
            ['Lignes invalides', (string) $summary['counters']['invalid_json']],
            ['Écartées par l\'origine', (string) $summary['counters']['filtered_origin']],
            ['Écartées par le filtrage', (string) $summary['counters']['skipped']],
            ['Sélectionnées', (string) $summary['counters']['selected']],
            ['Condensations appelées', (string) $summary['counters']['condensed']],
            ['Quota enseignant', sprintf('%s / %s (reste %s)', $summary['quota']['used'] ?? '?', $summary['quota']['limit'] ?? '?', $summary['quota']['remaining'] ?? '?')],
            ['Brouillon', (string) ($summary['output_path'] ?? 'aucun')],
        ]);

        if (!$summary['live']) {
            $io->note('Simulation : aucun appel externe, aucun fichier écrit. Ajouter --live (avec DISTILL_ENABLED=true) pour produire le brouillon.');
        }

        return Command::SUCCESS;
    }

    /**
     * Retire l'en-tête de contrat d'un brouillon (`<!-- context: ... -->` et
     * `<!-- sha256: ... -->`) pour ne réinjecter que le corps du bloc.
     */
    private static function stripContractHeader(string $content): string
    {
        $lines = explode("\n", $content);
        while ($lines !== [] && preg_match('/^<!--\s*(context:|sha256:)/i', trim($lines[0])) === 1) {
            array_shift($lines);
        }

        return rtrim(implode("\n", $lines), "\n");
    }
}
