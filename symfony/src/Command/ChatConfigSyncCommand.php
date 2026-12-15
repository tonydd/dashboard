<?php

namespace App\Command;

use App\Service\Chat\ChatAdminService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Resynchronisation manuelle de la configuration du middleware LLM : relit
 * GET /admin/config, met à jour le snapshot ChatLlmProfiles et liste les écarts
 * avec le snapshot précédent (mêmes dérives que le balayage scheduler, en
 * sortie console cette fois). Utile après un changement fait hors admin
 * (édition directe de llm-config.json sur home-server) ou pour vérifier l'état
 * sans ouvrir la page admin.
 *
 *   app:chat:config:sync
 */
#[AsCommand(
    name: 'app:chat:config:sync',
    description: 'Relit la configuration du middleware LLM, resynchronise le snapshot et liste les dérives avec la configuration précédente.',
)]
final class ChatConfigSyncCommand extends Command
{
    public function __construct(
        private readonly ChatAdminService $adminService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $result = $this->adminService->syncConfig();
        if (!$result['ok']) {
            $io->error('Middleware LLM injoignable : resynchronisation impossible.');

            return Command::FAILURE;
        }

        if ($result['drift'] === []) {
            $io->success('Configuration middleware resynchronisée, aucune dérive avec le snapshot précédent.');

            return Command::SUCCESS;
        }

        $io->writeln('<comment>Dérives constatées (snapshot précédent → configuration courante) :</comment>');
        $io->listing($result['drift']);

        return Command::SUCCESS;
    }
}