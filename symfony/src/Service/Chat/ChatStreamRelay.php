<?php

namespace App\Service\Chat;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Relais SSE d'une génération asynchrone : lit les événements publiés par le
 * worker Messenger (ChatEventBus) et les retransmet au navigateur jusqu'à
 * l'événement terminal (done/error). Un heartbeat périodique (callback
 * dédié) maintient la connexion ouverte, et l'état en base sert de repli
 * si les événements ont disparu (TTL expiré, worker mort) : un message déjà
 * done/error est rendu depuis la base, un message supprimé arrête le flux.
 * Le navigateur peut partir à tout moment : la génération continue dans le
 * worker, seul le relais s'arrête (le callback $emit lève alors).
 */
final class ChatStreamRelay
{
    public function __construct(
        private readonly ChatEventBus $eventBus,
        private readonly EntityManagerInterface $em,
        private readonly float $pollSeconds = 0.2,
        private readonly int $heartbeatSeconds = 5,
        private readonly int $stateCheckSeconds = 2,
    ) {
    }

    /**
     * @param callable(string, array<string, mixed>): void $emit
     * @param callable(): void $heartbeat
     */
    public function relay(int $messageId, callable $emit, callable $heartbeat): void
    {
        $cursor = 0;
        $lastHeartbeat = microtime(true);
        $lastStateCheck = 0.0;
        while (true) {
            foreach ($this->eventBus->fetch($messageId, $cursor) as $event) {
                ++$cursor;
                $emit($event['event'], $event['payload']);
                if ($event['event'] === 'done' || $event['event'] === 'error' || $event['event'] === 'stopped') {
                    return;
                }
            }

            $now = microtime(true);
            if ($now - $lastStateCheck >= $this->stateCheckSeconds) {
                $lastStateCheck = $now;
                if ($this->emitTerminalState($messageId, $emit)) {
                    return;
                }
            }
            if ($now - $lastHeartbeat >= $this->heartbeatSeconds) {
                $lastHeartbeat = $now;
                $heartbeat();
            }
            usleep((int) round($this->pollSeconds * 1000000));
        }
    }

    /**
     * Repli base de données : vrai si le flux peut s'arrêter (message
     * terminé, rendu depuis la base, ou supprimé).
     *
     * @param callable(string, array<string, mixed>): void $emit
     */
    private function emitTerminalState(int $messageId, callable $emit): bool
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT status, content, error, sources, middleware_payload, finished_at FROM chat_message WHERE id = ?',
            [$messageId],
        );
        if ($row === false) {
            return true; // Message supprimé : plus rien à attendre.
        }
        if ($row['status'] === 'done') {
            $emit('done', [
                'messageId' => $messageId,
                'status' => 'done',
                'content' => (string) $row['content'],
                'sources' => json_decode((string) ($row['sources'] ?? '[]'), true) ?? [],
                'payload' => json_decode((string) ($row['middleware_payload'] ?? 'null'), true),
            ]);

            return true;
        }
        if ($row['status'] === 'error') {
            $emit('error', ['messageId' => $messageId, 'message' => (string) ($row['error'] ?? 'Erreur lors de la génération.')]);

            return true;
        }
        if ($row['status'] === 'stopped') {
            // Arrêt demandé mais worker pas encore passé (finished_at absent) :
            // pas un état terminal affichable — le worker publiera « stopped »
            // avec le texte partiel. Repli seulement une fois finalisé.
            if ($row['finished_at'] === null) {
                return false;
            }
            $emit('stopped', [
                'messageId' => $messageId,
                'status' => 'stopped',
                'message' => 'Génération arrêtée.',
                'content' => (string) $row['content'],
                'payload' => json_decode((string) ($row['middleware_payload'] ?? 'null'), true),
            ]);

            return true;
        }

        // pending/running/waiting : la génération suit son cours.
        return false;
    }
}
