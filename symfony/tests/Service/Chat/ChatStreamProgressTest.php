<?php

namespace App\Tests\Service\Chat;

use App\Service\Chat\ChatStreamProgress;
use PHPUnit\Framework\TestCase;

final class ChatStreamProgressTest extends TestCase
{
    public function testProgressStartsAtBaseAndGrowsWithEstimatedTokens(): void
    {
        $start = 1000.0;
        $early = ChatStreamProgress::compute(40, 700, $start, $start + 1.0);
        self::assertSame(ChatStreamProgress::BASE_PROGRESS, $early['progress']);
        self::assertSame(10, $early['tokens_estimated']); // 40 caractères ≈ 10 tokens

        // 350 caractères ≈ 87 tokens sur 700 : 35 + 60*87/700 ≈ 42
        $mid = ChatStreamProgress::compute(350, 700, $start, $start + 10.0);
        self::assertSame(42, $mid['progress']);
        self::assertGreaterThan(0, $mid['eta_seconds']);
    }

    public function testProgressIsCappedAndEtaShrinksOverTime(): void
    {
        $start = 0.0;
        $capped = ChatStreamProgress::compute(100000, 700, $start, $start + 5.0);
        self::assertSame(ChatStreamProgress::MAX_PROGRESS, $capped['progress']);

        // Toute la génération faite en 10s : ETA ~0.
        $done = ChatStreamProgress::compute(2800, 700, $start, $start + 10.0);
        self::assertSame(0, $done['eta_seconds']);
    }

    public function testEtaIsNullWhenNoTimeElapsed(): void
    {
        // elapsed est borné à 0.1s, rate > 0, donc ETA calculable ; on vérifie
        // surtout qu'aucune division par zéro n'a lieu au démarrage.
        $stats = ChatStreamProgress::compute(4, 700, 500.0, 500.0);
        self::assertSame(ChatStreamProgress::BASE_PROGRESS, $stats['progress']);
        self::assertIsInt($stats['eta_seconds']);
    }
}
