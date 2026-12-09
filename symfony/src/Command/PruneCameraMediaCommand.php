<?php

namespace App\Command;

use App\Service\CameraEventRetention;
use App\Service\CameraMediaMaintenance;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Balayage manuel du volume média caméra : suppression des fichiers orphelins,
 * renseignement des tailles manquantes et application du budget d'espace.
 */
#[AsCommand(
    name: 'app:camera:prune-media',
    description: 'Nettoie le volume média caméra et applique le budget d’espace',
)]
class PruneCameraMediaCommand extends Command
{
    public function __construct(
        private readonly CameraMediaMaintenance $maintenance,
        private readonly CameraEventRetention $retention,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Affiche les actions sans rien supprimer')
            ->addOption('grace-hours', null, InputOption::VALUE_REQUIRED, 'Ignorer les fichiers plus récents que cette période (heures)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $graceHours = $input->getOption('grace-hours');
        $graceHours = is_numeric($graceHours) ? (int) $graceHours : null;

        $report = $this->maintenance->sweep(
            dryRun: (bool) $input->getOption('dry-run'),
            graceHours: $graceHours,
        );

        if ($report['orphans'] !== []) {
            $io->section('Fichiers orphelins');
            $io->listing($report['orphans']);
        } else {
            $io->writeln('Aucun fichier orphelin.');
        }

        if ((bool) $input->getOption('dry-run')) {
            $io->note('Simulation : rien n’a été supprimé ni modifié.');
        }

        $usage = $this->retention->mediaUsage();
        $io->section('Résumé');
        $io->listing([
            sprintf('Orphelins : %d', \count($report['orphans'])),
            sprintf('Tailles renseignées : %d', $report['backfilled']),
            sprintf('Occupation : %0.1f Go / %0.1f Go (%d %%)', $usage['usedBytes'] / 1073741824, $usage['budgetBytes'] / 1073741824, $usage['usedPercent']),
            sprintf('Événements conservés : %d', $usage['events']),
        ]);

        return Command::SUCCESS;
    }
}
