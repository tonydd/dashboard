<?php

namespace App\MessageHandler;

use App\Entity\ChatMessage;
use App\Enum\ChatMessageStatus;
use App\Message\GenerateChatReply;
use App\Service\Chat\ChatEventBus;
use App\Service\Chat\ChatStreamService;
use App\Service\NotificationQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Consomme GenerateChatReply (transport async) : seul endroit où la réponse
 * est générée. Le worker publie les événements sur le ChatEventBus (relais
 * SSE du ChatController côté navigateur) — la génération ne dépend plus de
 * la connexion du navigateur, qui peut partir à tout moment.
 *
 * Si le modèle local est indisponible, ChatStreamService passe le message en
 * Waiting : il est redispatché ici après RETRY_DELAY_SECONDS, jusqu'à
 * MAX_ATTEMPTS tentatives (au-delà : erreur définitive).
 *
 * À l'état terminal (done/error), l'appareil push à l'origine de la requête
 * reçoit une notification (NotificationQueue), s'il a pu être identifié.
 */
#[AsMessageHandler]
final readonly class GenerateChatReplyHandler
{
    private const MAX_ATTEMPTS = 30;

    public function __construct(
        private EntityManagerInterface $em,
        private ChatStreamService $streamService,
        private ChatEventBus $eventBus,
        private MessageBusInterface $bus,
        private NotificationQueue $queue,
    ) {
    }

    public function __invoke(GenerateChatReply $message): void
    {
        $chatMessage = $this->em->find(ChatMessage::class, $message->chatMessageId);
        if (!$chatMessage instanceof ChatMessage || !in_array($chatMessage->getStatus(), [ChatMessageStatus::Pending, ChatMessageStatus::Waiting], true)) {
            return;
        }

        // Pas de résumé ici : il est généré par le sweep de mémoire, 1 min après
        // la réponse de l'agent (voir ChatMemorySweepHandler). La commande
        // app:chat:summarize permet de forcer la génération immédiate.
        $emit = function (string $event, array $payload) use ($message): null {
            $this->eventBus->publish($message->chatMessageId, $event, $payload);

            return null;
        };
        try {
            $status = $this->streamService->generate($chatMessage, $emit, $message->attempt < self::MAX_ATTEMPTS);
        } catch (\Throwable) {
            // Sécurité : generate() gère ses propres erreurs, mais une panne
            // ici ne doit pas laisser le message en running (verrou bloqué).
            if (!in_array($chatMessage->getStatus(), [ChatMessageStatus::Done, ChatMessageStatus::Waiting], true)) {
                $chatMessage->setStatus(ChatMessageStatus::Error);
                $chatMessage->setError('Erreur interne lors de la génération.');
                $chatMessage->setFinishedAt(new \DateTimeImmutable());
                $this->em->flush();
                $emit('error', ['messageId' => $message->chatMessageId, 'message' => 'Erreur interne lors de la génération.']);
            }

            return;
        }

        if ($status === ChatMessageStatus::Waiting) {
            $this->bus->dispatch(new GenerateChatReply(
                $message->chatMessageId,
                $message->pushDeviceId,
                $message->attempt + 1,
            ), [new DelayStamp(GenerateChatReply::RETRY_DELAY_SECONDS * 1000)]);

            return;
        }

        // Annulation par l'utilisateur : statut terminal posé par l'endpoint
        // de stop, texte partiel conservé — pas de notification push (c'est
        // l'utilisateur qui l'a arrêtée) ni de relance.
        if ($status === ChatMessageStatus::Stopped) {
            return;
        }

        $this->notifyDevice($message->pushDeviceId, $status);
    }

    /**
     * Notification push de fin de génération, uniquement vers l'appareil qui
     * a envoyé la requête. Un échec d'envoi ne doit jamais altérer la réponse.
     */
    private function notifyDevice(?int $pushDeviceId, ChatMessageStatus $status): void
    {
        if ($pushDeviceId === null) {
            return;
        }
        $text = $status === ChatMessageStatus::Done
            ? 'Réponse prête.'
            : 'La génération de la réponse a échoué.';
        $connection = $this->em->getConnection();
        try {
            $connection->beginTransaction();
            $this->queue->enqueue(bin2hex(random_bytes(32)), 'chat', 'Minichat', $text, [$pushDeviceId], '/chat');
            $connection->commit();
        } catch (\Throwable) {
            if ($connection->isTransactionActive()) {
                try {
                    $connection->rollBack();
                } catch (\Throwable) {
                    // Le rollback a échoué : la connexion est dans un état
                    // inconnu, le worker sera redémarré par son time-limit.
                }
            }
        }
    }
}
