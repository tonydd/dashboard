<?php

namespace App\Scheduler\Handler;

use App\Scheduler\Message\ChatConfigSyncMessage;
use App\Service\Chat\ChatAdminService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Déclenche la resynchronisation périodique (voir ChatAdminService::syncConfig).
 * Les dérives sont journalisées par le service ; le handler n'a rien d'autre à
 * faire qu'appeler la méthode — pas de relance ni de correction automatique,
 * la configuration du middleware reste pilotée depuis l'admin.
 */
#[AsMessageHandler]
final readonly class ChatConfigSyncHandler
{
    public function __construct(
        private ChatAdminService $adminService,
    ) {
    }

    public function __invoke(ChatConfigSyncMessage $message): void
    {
        $this->adminService->syncConfig();
    }
}