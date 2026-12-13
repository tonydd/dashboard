<?php

namespace App\Command;

use App\Service\Chat\ChatDailyProfileService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Rejoue la consolidation nocturne du profil mémorisé sans attendre 04:30 :
 * relit les échanges de la journée écoulée (00:00-00:00 Europe/Paris) et
 * réécrit le profil de chaque utilisateur actif. Utile pour vérifier un
 * profil après un import manuel ou pour rattraper une nuit où le modèle local
 * était indisponible.
 *
 *   app:chat:profile:daily
 */
#[AsCommand(
    name: 'app:chat:profile:daily',
    description: 'Rejoue la consolidation nocturne des profils mémorisés du chat (journée écoulée, Europe/Paris).',
)]
final class ChatProfileDailyCommand extends Command
{
    public function __construct(private readonly ChatDailyProfileService $dailyProfileService)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $updated = $this->dailyProfileService->consolidate();

        $io->success(sprintf('%d profil(s) consolidé(s) pour la journée écoulée.', $updated));
        if ($updated === 0) {
            $io->writeln('Aucun profil réécrit : journée sans échange, ou modèle local indisponible (voir les logs « Chat : consolidation nocturne »).');
        }

        return Command::SUCCESS;
    }
}
