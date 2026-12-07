<?php

namespace App\Tests\Service\Chat;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatReplyTokensStats;
use PHPUnit\Framework\TestCase;

final class ChatReplyTokensStatsTest extends TestCase
{
    public function testExpectedFallsBackToMaxTokensWithoutHistory(): void
    {
        $keyValues = $this->keyValues([]);
        $stats = new ChatReplyTokensStats($keyValues);

        self::assertSame(4000, $stats->expected('pro', 4000));
        self::assertSame(700, $stats->expected('standard', 700));
    }

    public function testExpectedUsesRollingAverageCappedByMaxTokens(): void
    {
        $keyValues = $this->keyValues([
            'ChatReplyTokensRolling' => ['pro' => ['avg' => 620.0, 'n' => 5]],
        ]);
        $stats = new ChatReplyTokensStats($keyValues);

        // Réponses pro réelles (~620 tokens) : l'attendu remplace le plafond
        // de 4000, sinon la barre reste figée à mi-course.
        self::assertSame(620, $stats->expected('pro', 4000));
        // Plafonné par max_tokens si la moyenne le dépasse.
        self::assertSame(700, $stats->expected('standard', 700));
        // Plancher pour éviter les divisions quasi nulles.
        $low = $this->keyValues(['ChatReplyTokensRolling' => ['standard' => ['avg' => 10.0, 'n' => 3]]]);
        self::assertSame(ChatReplyTokensStats::MIN_EXPECTED, (new ChatReplyTokensStats($low))->expected('standard', 700));
    }

    public function testRecordBuildsExponentialAveragePerProfile(): void
    {
        // Dépôt mémoire partagé entre getValue et setValue pour suivre la
        // moyenne au fil des enregistrements.
        $store = [];
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturnCallback(
            function (KeyValueKey $key) use (&$store): mixed {
                return $store[$key->name] ?? null;
            }
        );
        $keyValues->method('setValue')->willReturnCallback(
            function (KeyValueKey $key, mixed $value) use (&$store): void {
                $store[$key->name] = $value;
            }
        );

        $stats = new ChatReplyTokensStats($keyValues);
        $stats->record('pro', 600);
        self::assertSame(['avg' => 600.0, 'n' => 1], $store['ChatReplyTokensRolling']['pro']);

        // 0.3 × 900 + 0.7 × 600 = 690 : la moyenne glisse vers la nouvelle réponse.
        $stats->record('pro', 900);
        self::assertSame(['avg' => 690.0, 'n' => 2], $store['ChatReplyTokensRolling']['pro']);

        // Les profils sont indépendants.
        $stats->record('standard', 300);
        self::assertSame(['avg' => 300.0, 'n' => 1], $store['ChatReplyTokensRolling']['standard']);
        self::assertSame(['avg' => 690.0, 'n' => 2], $store['ChatReplyTokensRolling']['pro']);
    }

    private function keyValues(array $values): KeyValueRepository
    {
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturnCallback(
            static fn (KeyValueKey $key): mixed => $values[$key->name] ?? null,
        );

        return $keyValues;
    }
}
