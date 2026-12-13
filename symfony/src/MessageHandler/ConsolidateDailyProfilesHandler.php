<?php

namespace App\MessageHandler;

use App\Message\ConsolidateDailyProfilesMessage;
use App\Service\Chat\ChatDailyProfileService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Consomme ConsolidateDailyProfilesMessage (transport async) : consolide le
 * profil de chaque utilisateur ayant échangé la veille. Ne plante JAMAIS — une
 * génération en cours sur le middleware local (409) ou un modèle indisponible
 * laisse simplement les profils en l'état, la nuit suivante reprend.
 */
#[AsMessageHandler]
final readonly class ConsolidateDailyProfilesHandler
{
    public function __construct(
        private ChatDailyProfileService $dailyProfileService,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ConsolidateDailyProfilesMessage $message): void
    {
        try {
            $updated = $this->dailyProfileService->consolidate();
            $this->logger->info('Chat : consolidation nocturne terminée.', ['profiles_updated' => $updated]);
        } catch (\Throwable $e) {
            $this->logger->warning('Chat : consolidation nocturne échouée.', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }
    }
}
