<?php

namespace App\Scheduler\Handler;

use App\Entity\ChatMessage;
use App\Enum\ChatMessageStatus;
use App\Repository\ChatMessageRepository;
use App\Scheduler\Message\ChatStaleGenerationSweepMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Filet de sécurité des générations chat interrompues : le worker Messenger
 * clôt ses erreurs lui-même (voir ChatStreamService), mais un process tué en
 * pleine génération (redémarrage, kill) laisse le message en running et le
 * verrou de génération de l'utilisateur posé — plus aucun envoi ni suppression
 * de conversation n'est alors possible. Ces messages sont passés en erreur :
 * l'utilisateur retrouve la main et peut relancer la réponse (endpoint retry).
 */
#[AsMessageHandler]
final readonly class ChatStaleGenerationSweepHandler
{
    /**
     * Marge large : une génération légitime lente (Réflexion, Investigation
     * multi-tours) doit pouvoir durer sans être interrompue par le sweep.
     */
    private const STALE_AFTER_MINUTES = 30;

    private const ERROR_MESSAGE = 'Génération interrompue (redémarrage du service). Relancez la réponse.';

    public function __construct(
        private EntityManagerInterface $em,
        private ChatMessageRepository $messages,
    ) {
    }

    public function __invoke(ChatStaleGenerationSweepMessage $message): void
    {
        $stale = $this->messages->findStaleInProgress(self::STALE_AFTER_MINUTES);
        if ($stale === []) {
            return;
        }

        /** @var ChatMessage $chatMessage */
        foreach ($stale as $chatMessage) {
            $chatMessage->setStatus(ChatMessageStatus::Error);
            $chatMessage->setError(self::ERROR_MESSAGE);
            $chatMessage->setFinishedAt(new \DateTimeImmutable());
        }
        $this->em->flush();
    }
}
