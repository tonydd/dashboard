<?php

namespace App\Tests\Service\Chat;

use App\Service\Chat\ChatStreamProgress;
use PHPUnit\Framework\TestCase;

final class ChatStreamProgressTest extends TestCase
{
    public function testProgressStartsAtBaseAndGrowsWithExpectedTokens(): void
    {
        $start = 1000.0;
        $early = ChatStreamProgress::compute(10, 700, $start, $start + 1.0);
        self::assertSame(ChatStreamProgress::BASE_PROGRESS, $early['progress']);
        self::assertSame(10, $early['tokens_estimated']);

        // 87 jetons sur un attendu de 700 : 35 + 60*87/700 ≈ 42
        $mid = ChatStreamProgress::compute(87, 700, $start, $start + 10.0);
        self::assertSame(42, $mid['progress']);
    }

    public function testProgressPacesOnExpectedLengthNotMaxTokens(): void
    {
        $start = 0.0;
        // 600 jetons : quasi fini sur un attendu de 700…
        $nearEnd = ChatStreamProgress::compute(600, 700, $start, $start + 10.0);
        self::assertSame(86, $nearEnd['progress']);
        // …mais à peine entamé sur un plafond de 4000 (mode pro) : la barre
        // ne doit pas rester figée à mi-course quand les réponses sont courtes.
        self::assertLessThan(50, ChatStreamProgress::compute(600, 4000, $start, $start + 10.0)['progress']);
    }

    public function testEtaHiddenUntilRateIsStableThenCapped(): void
    {
        $start = 100.0;
        // 1er jeton : trop peu de données et aucune calibration → ETA masquée
        // (les ETA absurdes de plusieurs jours venaient de là).
        $first = ChatStreamProgress::compute(1, 700, $start, $start + 30.0, $start + 30.0);
        self::assertNull($first['eta_seconds']);

        // 100 jetons : ETA calculée sur le débit depuis le premier jeton, pas
        // depuis le début (le temps de première token est exclu : 100 jetons en
        // 10s de flux → reste ~600 jetons ≈ 60s).
        $flow = ChatStreamProgress::compute(100, 700, $start, $start + 30.0, $start + 40.0);
        self::assertNotNull($flow['eta_seconds']);
        self::assertLessWithTolerance(60, $flow['eta_seconds'], 5);

        // Débit très lent : l'ETA affichée reste plafonnée.
        $slow = ChatStreamProgress::compute(100, 4000, $start, $start + 0.0, $start + 10.0);
        self::assertSame(ChatStreamProgress::ETA_MAX_SECONDS, $slow['eta_seconds']);

        // Mode Investigation : le plafond d'ETA est relevé (la réponse finale
        // arrive après plusieurs tours de recherche, 5 min serait faux très tôt).
        $investigation = ChatStreamProgress::compute(100, 8000, $start, $start + 0.0, $start + 100.0, ChatStreamProgress::ETA_MAX_SECONDS_INVESTIGATION);
        self::assertSame(ChatStreamProgress::ETA_MAX_SECONDS_INVESTIGATION, $investigation['eta_seconds']);
    }

    public function testEtaIsAvailableBeforeFirstTokenWithCalibration(): void
    {
        $start = 500.0;
        // Pré-remplissage attendu 8 s, débit appris 10 jetons/s, 200 jetons attendus.
        // Après 3 s : 5 s de pré-remplissage restantes + 200 / 10 = 20 s de génération.
        $beforeFirstToken = ChatStreamProgress::compute(
            0,
            200,
            $start,
            null,
            $start + 3.0,
            ChatStreamProgress::ETA_MAX_SECONDS,
            8.0,
            10.0,
        );
        self::assertNotNull($beforeFirstToken['eta_seconds']);
        self::assertSame(ChatStreamProgress::BASE_PROGRESS, $beforeFirstToken['progress']);
        self::assertLessWithTolerance(25, $beforeFirstToken['eta_seconds'], 1);

        // Début de génération : le débit appris prend le relais avant que le
        // débit observé ne soit fiable (moins de ETA_MIN_TOKENS jetons).
        $justStarted = ChatStreamProgress::compute(3, 200, $start, $start + 8.0, $start + 8.2, ChatStreamProgress::ETA_MAX_SECONDS, 8.0, 10.0);
        self::assertNotNull($justStarted['eta_seconds']);
        self::assertLessWithTolerance(20, $justStarted['eta_seconds'], 1);
    }

    public function testProgressIsCappedAndEtaShrinksToZeroAtEnd(): void
    {
        $start = 0.0;
        $capped = ChatStreamProgress::compute(100000, 700, $start, $start + 5.0);
        self::assertSame(ChatStreamProgress::MAX_PROGRESS, $capped['progress']);

        // Toute la génération faite en 10s : ETA ~0.
        $done = ChatStreamProgress::compute(700, 700, $start, $start + 10.0);
        self::assertSame(0, $done['eta_seconds']);
    }

    public function testPromptCharsSumsMessageContents(): void
    {
        self::assertSame(0, ChatStreamProgress::promptChars([]));
        self::assertSame(14, ChatStreamProgress::promptChars([
            ['role' => 'system', 'content' => 'abcdé'],
            ['role' => 'user', 'content' => 'fghijklmn'],
        ]));
    }

    private static function assertLessWithTolerance(int $expected, int $actual, int $tolerance): void
    {
        self::assertTrue(
            abs($actual - $expected) <= $tolerance,
            "Expected ~{$expected}±{$tolerance}, got {$actual}",
        );
    }
}
