<?php

namespace App\Command;

use App\Exception\DistillTeacherException;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\FillRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Mode « fill » de distillation : tâches synthétiques (aucune donnée
 * utilisateur) pour exploiter le quota quotidien du modèle enseignant.
 *
 *   app:distill:fill                      # simulation, aucun appel externe
 *   app:distill:fill --live --until 04:00 # exécution réelle, bornée à 04:00 locale
 *   app:distill:fill --live --input=taches.jsonl # + tâches écrites à la main
 *
 * S'ajoute à app:distill:run dans la même fenêtre 02:00-04:00 Europe/Paris
 * (après le run, s'il reste des requêtes à consommer). --live exige
 * DISTILL_FILL_ENABLED=true et une configuration OpenRouter complète, comme
 * app:distill:run.
 */
#[AsCommand(
    name: 'app:distill:fill',
    description: 'Tâches synthétiques pour exploiter le quota enseignant restant (simulation par défaut).',
)]
final class DistillFillCommand extends Command
{
    public function __construct(
        private readonly FillRunner $runner,
        private readonly DistillSettings $settings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('live', null, InputOption::VALUE_NONE, 'Exécution réelle : appels OpenRouter sur des tâches synthétiques')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'Heure locale de fin de fenêtre (HH:MM), défaut 04:00')
            ->addOption('max', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de tâches synthétiques générées dans ce run (plafonné au quota journalier)')
            ->addOption('input', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Fichier(s) JSONL de tâches écrites à la main, exécutées avant les tâches synthétiques')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Journée locale ciblée (AAAA-MM-JJ) ; défaut : aujourd\'hui');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $live = (bool) $input->getOption('live');
        if ($live && !$this->settings->fillEnabled()) {
            $io->error('Exécution réelle refusée : DISTILL_FILL_ENABLED n\'est pas à true.');

            return Command::FAILURE;
        }
        if (!$live && $this->settings->fillEnabled()) {
            $io->note('Simulation : aucun appel externe. Ajouter --live pour un run réel.');
        }

        $until = $input->getOption('until');
        if ($until !== null && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $until)) {
            $io->error('--until invalide : attendu HH:MM.');

            return Command::INVALID;
        }
        $max = $input->getOption('max');
        if ($max !== null && (!ctype_digit((string) $max) || (int) $max < 1)) {
            $io->error('--max doit être un entier positif.');

            return Command::INVALID;
        }
        $date = $input->getOption('date');
        if ($date !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
            $io->error('Date invalide : attendu AAAA-MM-JJ.');

            return Command::INVALID;
        }
        if ($date !== null && !$live) {
            // En simulation, la journée sert d'affichage ; en réel, le fill
            // travaille sur la journée locale ciblée (le quota est journalier UTC).
            $io->note('--date est ignoré sans --live : la simulation planifie la journée courante.');
            $date = null;
        }

        try {
            $summary = $this->runner->run(
                $live,
                $until === null ? null : (string) $until,
                $max === null ? null : (int) $max,
                $date === null ? null : (string) $date,
                array_map(static fn ($path): string => (string) $path, (array) $input->getOption('input')),
            );
        } catch (\InvalidArgumentException $e) {
            $io->error('Tâche écrite à la main refusée : '.$e->getMessage());

            return Command::INVALID;
        } catch (DistillTeacherException $e) {
            $io->error('Arrêt fail-closed : '.$e->reason.($e->retryAfterSeconds !== null ? ' (Retry-After '.$e->retryAfterSeconds.' s)' : ''));

            return Command::FAILURE;
        }

        $io->table(['Indicateur', 'Valeur'], [
            ['Run', (string) $summary['run_id']],
            ['Mode', $summary['live'] ? 'réel (tâches synthétiques)' : 'simulation'],
            ['Motif d\'arrêt', (string) $summary['stop_reason']],
            ['Tâches planifiées', (string) $summary['counters']['planned']],
            ['Tâches écrites à la main', (string) $summary['counters']['imported']],
            ['Appels enseignants', (string) $summary['counters']['requested']],
            ['Tâches abouties', (string) $summary['counters']['succeeded']],
            ['Déjà traitées', (string) $summary['counters']['already_done']],
            ['Échecs', (string) $summary['counters']['failed']],
            ['Enregistrements exportés', (string) $summary['counters']['exported']],
            ['Quota enseignant', sprintf('%s / %s (reste %s)', $summary['quota']['used'] ?? '?', $summary['quota']['limit'] ?? '?', $summary['quota']['remaining'] ?? '?')],
            ['Jeu de données', (string) $summary['dataset_path']],
            ['Journal', (string) $summary['log_path']],
        ]);

        if ($summary['rejected_records'] !== []) {
            $io->warning(sprintf('%d enregistrement(s) écarté(s) pour non-conformité au schéma.', count($summary['rejected_records'])));
        }

        return Command::SUCCESS;
    }
}
