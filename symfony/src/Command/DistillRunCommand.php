<?php

namespace App\Command;

use App\Exception\DistillSourceException;
use App\Exception\DistillTeacherException;
use App\Service\Distill\DistillRunRequest;
use App\Service\Distill\DistillRunner;
use App\Service\Distill\DistillSettings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Run nocturne de distillation (LFM3 local vs modèle enseignant OpenRouter).
 *
 *   app:distill:run                      # simulation sur la journée ciblée, aucun appel externe
 *   app:distill:run --date=2026-12-09 --dry-run --limit=3
 *   app:distill:run --live --until=04:00 # exécution réelle, bornée à 04:00 locale
 *
 * Sans option, la journée ciblée est la plus ancienne journée incomplète, sinon
 * la veille (heure locale). Les appels externes ne sont possibles qu'avec
 * --live, une configuration OpenRouter complète et DISTILL_ENABLED=true.
 */
#[AsCommand(
    name: 'app:distill:run',
    description: 'Produit le jeu de candidats de distillation d\'une journée (simulation par défaut).',
)]
final class DistillRunCommand extends Command
{
    public function __construct(
        private readonly DistillRunner $runner,
        private readonly DistillSettings $settings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Journée locale ciblée (AAAA-MM-JJ) ; défaut : plus ancienne journée incomplète, sinon la veille')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simulation : lecture et anonymisation seulement, aucun appel réseau (comportement par défaut)')
            ->addOption('live', null, InputOption::VALUE_NONE, 'Exécution réelle : récupération, modèle enseignant et rejeu local')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de tours aboutis dans ce run')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'Heure locale de fin de fenêtre (HH:MM), défaut 04:00')
            ->addOption('oldest', null, InputOption::VALUE_NONE, 'Cible la première conversation de l\'historique (limite par défaut : 1 tour)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = !$input->getOption('live');
        if ($input->getOption('live') && $input->getOption('dry-run')) {
            $io->error('--live et --dry-run sont exclusifs.');

            return Command::INVALID;
        }
        if (!$dryRun && !$this->settings->enabled()) {
            $io->error('Exécution réelle refusée : DISTILL_ENABLED n\'est pas à true.');

            return Command::FAILURE;
        }

        $date = $input->getOption('date');
        if ($date !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
            $io->error('Date invalide : attendu AAAA-MM-JJ.');

            return Command::INVALID;
        }
        $limit = $input->getOption('limit');
        if ($limit !== null && (!ctype_digit((string) $limit) || (int) $limit < 1)) {
            $io->error('--limit doit être un entier positif.');

            return Command::INVALID;
        }

        try {
            $summary = $this->runner->run(new DistillRunRequest(
                targetDate: $date === null ? null : (string) $date,
                dryRun: $dryRun,
                limit: $limit === null ? ($input->getOption('oldest') ? 1 : null) : (int) $limit,
                until: $input->getOption('until'),
                oldest: (bool) $input->getOption('oldest'),
            ));
        } catch (DistillTeacherException $e) {
            $io->error('Arrêt fail-closed : '.$e->reason.($e->retryAfterSeconds !== null ? ' (Retry-After '.$e->retryAfterSeconds.' s)' : ''));

            return Command::FAILURE;
        } catch (DistillSourceException $e) {
            $io->error('Source indisponible : '.$e->reason);

            return Command::FAILURE;
        }

        $io->table(['Indicateur', 'Valeur'], [
            ['Run', (string) $summary['run_id']],
            ['Journée locale', (string) $summary['target_date']],
            ['Mode', $summary['dry_run'] ? 'simulation' : 'réel'],
            ['Motif d\'arrêt', (string) $summary['stop_reason']],
            ['Tours découverts', (string) $summary['counters']['discovered']],
            ['Tours éligibles', (string) $summary['counters']['eligible']],
            ['Tours aboutis', (string) $summary['counters']['processed']],
            ['Tours écartés', (string) $summary['counters']['skipped']],
            ['Tours en simulation', (string) $summary['counters']['dry_run']],
            ['Tours déjà traités', (string) $summary['counters']['already_done']],
            ['Tours en échec', (string) $summary['counters']['failed']],
            ['Enregistrements exportés', (string) $summary['counters']['exported']],
            ['Quota enseignant', sprintf('%s / %s (reste %s)', $summary['quota']['used'] ?? '?', $summary['quota']['limit'] ?? '?', $summary['quota']['remaining'] ?? '?')],
            ['Jeu de données', (string) $summary['dataset_path']],
            ['Journal', (string) $summary['log_path']],
        ]);

        if ($summary['rejected_records'] !== []) {
            $io->warning(sprintf('%d enregistrement(s) écarté(s) pour non-conformité au schéma.', count($summary['rejected_records'])));
        }
        if ($summary['dry_run']) {
            $io->note('Simulation : aucun appel externe n\'a été effectué. Utiliser --live (avec DISTILL_ENABLED=true) pour un run réel.');
        }

        return Command::SUCCESS;
    }
}
