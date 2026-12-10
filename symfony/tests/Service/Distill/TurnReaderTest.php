<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\TurnCandidate;
use App\Service\Distill\TurnReader;
use PHPUnit\Framework\TestCase;

final class TurnReaderTest extends TestCase
{
    private function row(int $id, string $role, string $content, string $createdAt, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'conversation_id' => 7,
            'role' => $role,
            'content' => $content,
            'mode' => 'local',
            'level' => 'standard',
            'status' => 'done',
            'sources' => [],
            'created_at' => $createdAt,
        ], $overrides);
    }

    public function testOneCompletedTurnPerUserMessageWithChronologicalContext(): void
    {
        $rows = [
            $this->row(1, 'user', 'Première question', '2026-12-09 10:00:00'),
            $this->row(2, 'assistant', 'Première réponse', '2026-12-09 10:00:04'),
            $this->row(3, 'user', 'Deuxième question', '2026-12-09 10:01:00'),
            $this->row(4, 'assistant', 'Deuxième réponse', '2026-12-09 10:01:05'),
        ];

        $turns = TurnReader::selectTurns($rows, new \DateTimeZone('Europe/Paris'));

        self::assertCount(2, $turns, 'Une conversation de 2 tours produit 2 enregistrements.');
        self::assertSame(1, $turns[0]->userMessageId);
        self::assertSame(2, $turns[0]->assistantMessageId);
        self::assertSame(3, $turns[1]->userMessageId);
        self::assertSame(4, $turns[1]->assistantMessageId);
        self::assertTrue($turns[0]->isEligible());
        self::assertTrue($turns[1]->isEligible());
        self::assertSame(2, $turns[1]->turnIndex);
    }

    public function testUserMessageWithoutAssistantIsAwaitingNotProcessed(): void
    {
        $turn = TurnReader::selectTurns(
            [$this->row(1, 'user', 'Question sans réponse', '2026-12-09 10:00:00')],
            new \DateTimeZone('Europe/Paris'),
        )[0];

        self::assertFalse($turn->isEligible());
        self::assertSame('awaiting_assistant', $turn->ineligibilityReason());
    }

    public function testPendingOrStoppedAssistantIsNotEligible(): void
    {
        $running = TurnReader::selectTurns([
            $this->row(1, 'user', 'Question', '2026-12-09 10:00:00'),
            $this->row(2, 'assistant', 'Réponse partielle', '2026-12-09 10:00:04', ['status' => 'running']),
        ], new \DateTimeZone('Europe/Paris'))[0];
        self::assertSame('awaiting_assistant', $running->ineligibilityReason());

        $stopped = TurnReader::selectTurns([
            $this->row(1, 'user', 'Question', '2026-12-09 10:00:00'),
            $this->row(2, 'assistant', 'Réponse partielle', '2026-12-09 10:00:04', ['status' => 'stopped']),
        ], new \DateTimeZone('Europe/Paris'))[0];
        self::assertSame('assistant_stopped', $stopped->ineligibilityReason());
    }

    public function testInvestigationAndAssistantLevelsAreOutOfScopeForV1(): void
    {
        foreach (['research', 'assistant'] as $level) {
            $turn = TurnReader::selectTurns([
                $this->row(1, 'user', 'Question', '2026-12-09 10:00:00', ['level' => $level]),
                $this->row(2, 'assistant', 'Réponse', '2026-12-09 10:00:04', ['level' => $level]),
            ], new \DateTimeZone('Europe/Paris'))[0];

            self::assertSame('unsupported_level', $turn->ineligibilityReason());
        }
    }

    public function testEmptyConversationContentIsSkipped(): void
    {
        $turn = TurnReader::selectTurns([
            $this->row(1, 'user', '   ', '2026-12-09 10:00:00'),
            $this->row(2, 'assistant', 'Réponse', '2026-12-09 10:00:04'),
        ], new \DateTimeZone('Europe/Paris'))[0];

        self::assertSame('empty_user_message', $turn->ineligibilityReason());
    }

    public function testPrefixEndsWithTheTargetUserMessageAndExcludesLaterOnes(): void
    {
        [$messages, $truncated] = TurnReader::buildPrefix([
            ['role' => 'user', 'content' => 'Avant', 'created_at' => '2026-12-09 09:00:00'],
            ['role' => 'assistant', 'content' => 'Réponse avant', 'created_at' => '2026-12-09 09:00:03'],
            ['role' => 'assistant', 'content' => '   ', 'created_at' => '2026-12-09 09:00:04'],
        ], 'Question courante', 8);

        self::assertFalse($truncated);
        self::assertSame(
            [
                ['role' => 'user', 'content' => 'Avant'],
                ['role' => 'assistant', 'content' => 'Réponse avant'],
                ['role' => 'user', 'content' => 'Question courante'],
            ],
            $messages,
            'Les messages vides sont écartés et le tour ciblé clôt le préfixe.',
        );
    }

    public function testPrefixIsTruncatedToTheApplicationHistoryWindow(): void
    {
        $prefix = [];
        for ($i = 0; $i < 12; ++$i) {
            $prefix[] = [
                'role' => $i % 2 === 0 ? 'user' : 'assistant',
                'content' => 'message '.$i,
                'created_at' => '2026-12-09 09:00:0'.$i,
            ];
        }

        [$messages, $truncated] = TurnReader::buildPrefix($prefix, 'Question', 8);

        self::assertTrue($truncated);
        self::assertCount(9, $messages, '8 messages d\'historique + le tour courant.');
        self::assertSame('message 4', $messages[0]['content']);
        self::assertSame('Question', $messages[array_key_last($messages)]['content']);
    }

    public function testTurnsOfSeveralConversationsAreKeptSeparate(): void
    {
        $rows = [
            $this->row(1, 'user', 'A1', '2026-12-09 10:00:00'),
            $this->row(2, 'assistant', 'A2', '2026-12-09 10:00:01'),
            $this->row(3, 'user', 'B1', '2026-12-09 11:00:00', ['conversation_id' => 8]),
            $this->row(4, 'assistant', 'B2', '2026-12-09 11:00:01', ['conversation_id' => 8]),
        ];

        $turns = TurnReader::selectTurns($rows, new \DateTimeZone('Europe/Paris'));

        self::assertCount(2, $turns);
        self::assertSame(7, $turns[0]->conversationId);
        self::assertSame(8, $turns[1]->conversationId);
        self::assertSame(1, $turns[1]->turnIndex, 'L\'index de tour est propre à chaque conversation.');
    }

    public function testUnparseableTimestampIsIgnored(): void
    {
        $turn = TurnReader::selectTurns([
            $this->row(1, 'user', 'Question', 'pas-une-date'),
        ], new \DateTimeZone('Europe/Paris'));

        self::assertSame([], $turn);
    }
}
