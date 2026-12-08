<?php

namespace App\Tests\Service\Chat;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatProgressStats;
use PHPUnit\Framework\TestCase;

final class ChatProgressStatsTest extends TestCase
{
    public function testCalibrationUsesDefaultsWithoutHistory(): void
    {
        $store = [];
        $stats = new ChatProgressStats($this->keyValues($store));
        $calibration = $stats->calibration('standard', 360);

        // Aucune mesure : 200 jetons attendus au débit par défaut, plus le
        // pré-remplissage (360 caractères ≈ 100 jetons de prompt).
        $justStarted = $calibration->compute(0, 200, microtime(true), null);
        self::assertIsInt($justStarted['eta_seconds']);
        self::assertGreaterThanOrEqual(25, $justStarted['eta_seconds']);
    }

    public function testRecordGenerationLearnsThroughputPrefillAndCharRatio(): void
    {
        $store = [];
        $stats = new ChatProgressStats($this->keyValues($store));

        // Mesures d'un flux llama.cpp : 300 jetons de prompt pré-remplis en 0,5 s,
        // 40 jetons générés à 12 jetons/s, 140 caractères de texte produits.
        $stats->recordGeneration('standard', 140, 40, 300, 500.0, 12.0);

        self::assertSame(12.0, $store['ChatThroughputStats']['standard']['tokensPerSecond']);
        self::assertSame(600.0, $store['ChatThroughputStats']['standard']['prefillPerSecond']);
        self::assertSame(3.5, $store['ChatThroughputStats']['standard']['charsPerToken']);
        self::assertSame(1, $store['ChatThroughputStats']['standard']['n']);

        // Deuxième mesure plus rapide : moyenne glissante (0,3 de la nouvelle valeur).
        $stats->recordGeneration('standard', 140, 40, 300, 500.0, 22.0);
        self::assertSame(15.0, $store['ChatThroughputStats']['standard']['tokensPerSecond']);
        self::assertSame(2, $store['ChatThroughputStats']['standard']['n']);
    }

    public function testRecordGenerationIgnoresMeasurementsTheModelDoesNotSend(): void
    {
        $store = [];
        $stats = new ChatProgressStats($this->keyValues($store));
        $stats->recordGeneration('pro', 0, null, null, null, null);

        self::assertArrayNotHasKey('ChatThroughputStats', $store);
    }

    public function testStageSecondsUsesDefaultsThenMeasures(): void
    {
        $store = [];
        $stats = new ChatProgressStats($this->keyValues($store));

        // Sans mesure : repli par défaut de l'étape, et génération estimée au
        // débit appris pour la synthèse.
        self::assertSame(10.0, $stats->stageSeconds('standard', 'search', 200));
        self::assertSame(200 / ChatProgressStats::DEFAULT_TOKENS_PER_SECOND, $stats->stageSeconds('standard', 'synthesis', 200));

        $stats->recordStage('standard', 'search', 20.0);
        self::assertSame(20.0, $stats->stageSeconds('standard', 'search', 200));
        $stats->recordStage('standard', 'search', 10.0);
        self::assertSame(17.0, $stats->stageSeconds('standard', 'search', 200)); // 0,3 × 10 + 0,7 × 20
    }

    public function testRemainingSecondsAddsCurrentStageRemainderAndFollowingStages(): void
    {
        $store = [];
        $stats = new ChatProgressStats($this->keyValues($store));
        $stats->recordStage('standard', 'search', 10.0);
        $stats->recordStage('standard', 'reading', 6.0);
        $stats->recordStage('standard', 'synthesis', 20.0);

        // Recherche entamée depuis 4 s : 6 s restantes + lecture 6 s + synthèse 20 s.
        self::assertSame(32, $stats->remainingSeconds('standard', 'search', 4.0, 200, 300));
        // Étape déjà dépassée : seul l'aval compte.
        self::assertSame(26, $stats->remainingSeconds('standard', 'search', 30.0, 200, 300));
        // Dernière étape : rien après elle.
        self::assertSame(0, $stats->remainingSeconds('standard', 'synthesis', 25.0, 200, 300));
        // Plafond du mode.
        self::assertSame(5, $stats->remainingSeconds('standard', 'search', 0.0, 200, 5));
    }

    /**
     * @param array<string, mixed> $store dépôt mémoire partagé entre getValue et setValue
     */
    private function keyValues(array &$store): KeyValueRepository
    {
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

        return $keyValues;
    }
}
