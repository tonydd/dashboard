<?php

namespace App\Command;

use App\Exception\DistillSourceException;
use App\Service\Distill\DistillRunner;
use App\Service\Distill\DistillSettings;
use App\Service\Distill\TurnReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Inventaire en lecture seule de l'historique exploitable par la distillation.
 *
 *   app:distill:inspect                # veille
 *   app:distill:inspect --date=2026-12-09
 *
 * Aucun appel externe, aucune écriture : seuls des compteurs et des empreintes
 * sont affichés, jamais un contenu de conversation.
 */
#[AsCommand(
    name: 'app:distill:inspect',
    description: 'Inventaire en lecture seule des tours exploitables d\'une journée (sans contenu).',
)]
final class DistillInspectCommand extends Command
{
    public function __construct(
        private readonly TurnReader $reader,
        private readonly DistillRunner $runner,
        private readonly DistillSettings $settings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('date', null, InputOption::VALUE_REQUIRED, 'Journée locale inspectée (AAAA-MM-JJ) ; défaut : la veille');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $timezone = new \DateTimeZone($this->settings->timezone());
        $date = $input->getOption('date');
        if ($date !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
            $io->error('Date invalide : attendu AAAA-MM-JJ.');

            return Command::INVALID;
        }
        $targetDate = $date === null ? new \DateTimeImmutable('now', $timezone) : new \DateTimeImmutable((string) $date, $timezone);
        $targetDate = $targetDate->format('Y-m-d');

        try {
            $this->reader->assertReadOnlySession();
            [$fromUtc, $toUtc] = $this->runner->localDayBoundsUtc($targetDate, $timezone);
            $turns = TurnReader::selectTurns($this->reader->messagesBetween($fromUtc, $toUtc), $timezone);
        } catch (DistillSourceException $e) {
            $io->error('Source indisponible : '.$e->reason);

            return Command::FAILURE;
        }

        $reasons = [];
        $eligible = 0;
        foreach ($turns as $turn) {
            $reason = $turn->ineligibilityReason();
            if ($reason === null) {
                ++$eligible;
                continue;
            }
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        }
        ksort($reasons);

        $rows = [['Tours terminés exploitables', (string) $eligible], ['Tours écartés', (string) (count($turns) - $eligible)]];
        foreach ($reasons as $reason => $count) {
            $rows[] = ['  dont '.$reason, (string) $count];
        }

        $io->section('Inventaire du '.$targetDate.' ('.count($turns).' tour(s) découvert(s), lecture seule)');
        $io->table(['Indicateur', 'Valeur'], $rows);
        $io->note('Aucun contenu de conversation n\'est affiché ; le mode simulation s\'exécute avec app:distill:run --dry-run.');

        return Command::SUCCESS;
    }
}
