<?php

namespace App\Service\Distill;

use App\Exception\DistillSourceException;
use Doctrine\DBAL\Connection;

/**
 * Lecture seule de l'historique de conversations pour la distillation.
 *
 * Aucune entité Doctrine ni EntityManager n'est utilisée : uniquement des
 * SELECT sur la connexion « source », dont la session est basculée en lecture
 * seule dès l'ouverture. Une écriture accidentelle y serait donc refusée par
 * le serveur MySQL, en plus de l'absence totale de code d'écriture ici.
 *
 * Le découpage des tours est isolé dans des fonctions pures (selectTurns,
 * buildPrefix) pour être testable sans base.
 */
final readonly class TurnReader
{
    public function __construct(private Connection $sourceConnection)
    {
    }

    /**
     * Bascule la session en lecture seule et vérifie que le serveur l'a
     * effectivement appliquée. À appeler avant toute lecture : c'est la preuve
     * que le run ne peut pas modifier la base des conversations.
     */
    public function assertReadOnlySession(): void
    {
        try {
            $this->sourceConnection->executeStatement('SET SESSION TRANSACTION READ ONLY');
            $flag = $this->sourceConnection->fetchOne('SELECT @@transaction_read_only');
        } catch (\Throwable $e) {
            throw new DistillSourceException('source_read_only_check_failed', 'Impossible de vérifier le mode lecture seule de la base source.', $e);
        }

        if ((int) $flag !== 1) {
            throw new DistillSourceException('source_read_only_not_applied', 'La base source refuse le mode lecture seule : arrêt avant toute lecture.');
        }
    }

    /**
     * Horodatage du plus ancien message de chat, pour cibler la première
     * conversation de l'historique. Lecture seule, aucune donnée renvoyée.
     */
    public function oldestMessageAtUtc(): ?\DateTimeImmutable
    {
        try {
            $value = $this->sourceConnection->fetchOne('SELECT MIN(created_at) FROM chat_message');
        } catch (\Throwable $e) {
            throw new DistillSourceException('source_query_failed', 'Lecture du plus ancien message impossible.', $e);
        }
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Messages d'un intervalle de dates locales, avec leurs conversations.
     *
     * @return array<int, array{id: int, conversation_id: int, role: string, content: string, mode: string, level: string, status: string, sources: array<int, array{id: int, title: string, url: string}>, created_at: string}>
     */
    public function messagesBetween(\DateTimeImmutable $fromUtc, \DateTimeImmutable $toUtc): array
    {
        try {
            $rows = $this->sourceConnection->fetchAllAssociative(
                <<<'SQL'
                SELECT id, conversation_id, role, content, mode, level, status, sources, created_at
                FROM chat_message
                WHERE created_at >= :from AND created_at < :to
                ORDER BY conversation_id ASC, created_at ASC, id ASC
                SQL,
                [
                    'from' => $fromUtc->format('Y-m-d H:i:s'),
                    'to' => $toUtc->format('Y-m-d H:i:s'),
                ],
            );
        } catch (\Throwable $e) {
            throw new DistillSourceException('source_query_failed', 'Lecture des messages impossible : schéma inattendu ou base indisponible.', $e);
        }

        return array_map(static function (array $row): array {
            $sources = json_decode((string) ($row['sources'] ?? ''), true);
            $clean = [];
            foreach (is_array($sources) ? $sources : [] as $source) {
                if (!is_array($source) || !isset($source['url'])) {
                    continue;
                }
                $clean[] = [
                    'id' => (int) ($source['id'] ?? 0),
                    'title' => (string) ($source['title'] ?? ''),
                    'url' => (string) $source['url'],
                ];
            }

            return [
                'id' => (int) $row['id'],
                'conversation_id' => (int) $row['conversation_id'],
                'role' => (string) $row['role'],
                'content' => (string) $row['content'],
                'mode' => (string) $row['mode'],
                'level' => (string) $row['level'],
                'status' => (string) $row['status'],
                'sources' => $clean,
                'created_at' => (string) $row['created_at'],
            ];
        }, $rows);
    }

    /**
     * Messages de la conversation strictement antérieurs au message ciblé.
     *
     * @return array<int, array{role: string, content: string, created_at: string}>
     */
    public function conversationPrefix(int $conversationId, int $messageId, \DateTimeImmutable $before): array
    {
        try {
            $rows = $this->sourceConnection->fetchAllAssociative(
                <<<'SQL'
                SELECT id, role, content, created_at
                FROM chat_message
                WHERE conversation_id = :conversation
                  AND (created_at < :before OR (created_at = :before AND id < :id))
                ORDER BY created_at ASC, id ASC
                SQL,
                [
                    'conversation' => $conversationId,
                    'before' => $before->format('Y-m-d H:i:s'),
                    'id' => $messageId,
                ],
            );
        } catch (\Throwable $e) {
            throw new DistillSourceException('source_query_failed', 'Lecture du préfixe de conversation impossible.', $e);
        }

        return array_map(static fn (array $row): array => [
            'role' => (string) $row['role'],
            'content' => (string) $row['content'],
            'created_at' => (string) $row['created_at'],
        ], $rows);
    }

    /**
     * Assemble les tours terminés à partir des messages d'une journée.
     *
     * Chaque message user de la journée ouvre un tour ; sa réponse est le
     * premier message assistant non vide qui le suit dans la même
     * conversation. Un message assistant orphelin ne crée pas de tour.
     *
     * @param array<int, array{id: int, conversation_id: int, role: string, content: string, mode: string, level: string, status: string, sources: array<int, array{id: int, title: string, url: string}>, created_at: string}> $rows
     *
     * @return array<int, TurnCandidate>
     */
    public static function selectTurns(array $rows, \DateTimeZone $timezone): array
    {
        $byConversation = [];
        foreach ($rows as $row) {
            $byConversation[$row['conversation_id']][] = $row;
        }

        $turns = [];
        foreach ($byConversation as $conversationId => $messages) {
            usort($messages, static fn (array $a, array $b) => [$a['created_at'], $a['id']] <=> [$b['created_at'], $b['id']]);
            $index = 0;
            foreach ($messages as $position => $message) {
                if ($message['role'] !== 'user') {
                    continue;
                }
                ++$index;
                $assistant = null;
                for ($next = $position + 1; $next < count($messages); ++$next) {
                    if ($messages[$next]['role'] === 'assistant' && trim($messages[$next]['content']) !== '') {
                        $assistant = $messages[$next];
                        break;
                    }
                }
                $userAt = self::toDateTime($message['created_at'], $timezone);
                if ($userAt === null) {
                    continue;
                }
                $turns[] = new TurnCandidate(
                    conversationId: (int) $conversationId,
                    userMessageId: (int) $message['id'],
                    assistantMessageId: $assistant === null ? null : (int) $assistant['id'],
                    userMessageAt: $userAt,
                    assistantMessageAt: $assistant === null ? null : self::toDateTime($assistant['created_at'], $timezone),
                    level: $message['level'],
                    mode: $message['mode'],
                    assistantStatus: $assistant['status'] ?? 'pending',
                    userContent: $message['content'],
                    assistantContent: $assistant['content'] ?? '',
                    storedSources: $assistant['sources'] ?? [],
                    turnIndex: $index,
                );
            }
        }

        return $turns;
    }

    /**
     * Préfixe transmis aux deux modèles : messages antérieurs non vides,
     * bornés à la fenêtre glissante de l'application, puis message user du tour.
     *
     * @param array<int, array{role: string, content: string, created_at: string}> $prefix
     *
     * @return array{0: array<int, array{role: string, content: string}>, 1: bool} messages et indicateur de troncature
     */
    public static function buildPrefix(array $prefix, string $userContent, int $historyMessages): array
    {
        $history = [];
        foreach ($prefix as $message) {
            $content = $message['content'];
            if (trim($content) === '' || !in_array($message['role'], ['user', 'assistant'], true)) {
                continue;
            }
            $history[] = ['role' => $message['role'], 'content' => $content];
        }

        $truncated = count($history) > $historyMessages;
        if ($truncated) {
            $history = array_slice($history, -$historyMessages);
        }
        $history[] = ['role' => 'user', 'content' => $userContent];

        return [$history, $truncated];
    }

    private static function toDateTime(string $value, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        try {
            // Les colonnes DATETIME sont écrites en heure locale applicative.
            return new \DateTimeImmutable($value, $timezone);
        } catch (\Exception) {
            return null;
        }
    }
}
