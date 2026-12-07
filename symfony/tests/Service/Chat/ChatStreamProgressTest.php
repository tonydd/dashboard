<?php

namespace App\Tests\Service\Chat;

use App\Service\Chat\ChatStreamProgress;
use PHPUnit\Framework\TestCase;

final class ChatStreamProgressTest extends TestCase
{
    public function testProgressStartsAtBaseAndGrowsWithExpectedTokens(): void
    {
        $start = 1000.0;
        $early = ChatStreamProgress::compute(40, 700, $start, $start + 1.0);
        self::assertSame(ChatStreamProgress::BASE_PROGRESS, $early['progress']);
        self::assertSame(10, $early['tokens_estimated']); // 40 caractères ≈ 10 tokens

        // 350 caractères ≈ 87 tokens sur un attendu de 700 : 35 + 60*87/700 ≈ 42
        $mid = ChatStreamProgress::compute(350, 700, $start, $start + 10.0);
        self::assertSame(42, $mid['progress']);
    }

    public function testProgressPacesOnExpectedLengthNotMaxTokens(): void
    {
        $start = 0.0;
        // 2400 caractères ≈ 600 tokens : quasi fini sur un attendu de 700…
        $nearEnd = ChatStreamProgress::compute(2400, 700, $start, $start + 10.0);
        self::assertSame(86, $nearEnd['progress']);
        // …mais à peine entamé sur un plafond de 4000 (mode pro) : la barre
        // ne doit pas rester figée à mi-course quand les réponses sont courtes.
        self::assertLessThan(50, ChatStreamProgress::compute(2400, 4000, $start, $start + 10.0)['progress']);
    }

    public function testEtaHiddenUntilRateIsStableThenCapped(): void
    {
        $start = 100.0;
        // 1er token : trop peu de données pour un débit fiable → ETA masquée
        // (les ETA absurdes de plusieurs jours venaient de là).
        $first = ChatStreamProgress::compute(4, 700, $start, $start + 30.0, $start + 30.0);
        self::assertNull($first['eta_seconds']);

        // 100 tokens (400 caractères) : ETA calculée sur le débit depuis le
        // premier token, pas depuis le début (le temps de première token est
        // exclu : 100 tokens en 10s de flux → reste ~600 tokens ≈ 60s).
        $flow = ChatStreamProgress::compute(400, 700, $start, $start + 30.0, $start + 40.0);
        self::assertNotNull($flow['eta_seconds']);
        self::assertLessWithTolerance(60, $flow['eta_seconds'], 5);

        // Débit très lent : l'ETA affichée reste plafonnée.
        $slow = ChatStreamProgress::compute(400, 4000, $start, $start + 0.0, $start + 10.0);
        self::assertSame(ChatStreamProgress::ETA_MAX_SECONDS, $slow['eta_seconds']);

        // Mode Investigation : le plafond d'ETA est relevé (la réponse finale
        // arrive après plusieurs tours de recherche, 5 min serait faux très tôt).
        $investigation = ChatStreamProgress::compute(400, 8000, $start, $start + 0.0, $start + 100.0, ChatStreamProgress::ETA_MAX_SECONDS_INVESTIGATION);
        self::assertSame(ChatStreamProgress::ETA_MAX_SECONDS_INVESTIGATION, $investigation['eta_seconds']);
    }

    public function testProgressIsCappedAndEtaShrinksToZeroAtEnd(): void
    {
        $start = 0.0;
        $capped = ChatStreamProgress::compute(100000, 700, $start, $start + 5.0);
        self::assertSame(ChatStreamProgress::MAX_PROGRESS, $capped['progress']);

        // Toute la génération faite en 10s : ETA ~0.
        $done = ChatStreamProgress::compute(2800, 700, $start, $start + 10.0);
        self::assertSame(0, $done['eta_seconds']);
    }

    private static function assertLessWithTolerance(int $expected, int $actual, int $tolerance): void
    {
        self::assertTrue(
            abs($actual - $expected) <= $tolerance,
            "Expected ~{$expected}±{$tolerance}, got {$actual}",
        );
    }
}
