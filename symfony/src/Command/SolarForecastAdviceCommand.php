<?php

namespace App\Command;

use App\Service\Solar\SolarForecastAdviceService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Boucle de réglage du modèle local : relance la prévision solaire
 * journalière à la demande (le scheduler la tire déjà tous les jours à
 * 04:45), affiche le payload sans écrire (--dry-run) ou les messages qui
 * seraient envoyés au LLM sans appel (--show-prompt).
 */
#[AsCommand(
    name: 'app:solar:forecast:advice',
    description: 'Calcule la prévision solaire journalière (base physique + LLM local) et la stocke dans KeyValue',
)]
final class SolarForecastAdviceCommand extends Command
{
    public function __construct(private readonly SolarForecastAdviceService $adviceService)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Calcule et affiche le payload sans écrire dans KeyValue');
        $this->addOption('show-prompt', null, InputOption::VALUE_NONE, 'Affiche les messages envoyés au LLM, sans appel LLM');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('show-prompt')) {
            $messages = $this->adviceService->buildPrompt();
            if ($messages === null) {
                $io->error('Météo indisponible : pas de prompt possible.');

                return Command::FAILURE;
            }
            foreach ($messages as $message) {
                $io->writeln('<info>['.$message['role'].']</info>');
                $io->writeln($message['content']);
                $io->newLine();
            }

            return Command::SUCCESS;
        }

        $payload = $this->adviceService->update((bool) $input->getOption('dry-run'));
        if ($payload === null) {
            $io->error('Prévision indisponible (météo injoignable) : payload disponible:false stocké.');

            return Command::FAILURE;
        }
        $io->writeln((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}