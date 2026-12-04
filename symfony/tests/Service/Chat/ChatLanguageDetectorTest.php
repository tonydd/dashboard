<?php

namespace App\Tests\Service\Chat;

use App\Service\Chat\ChatLanguageDetector;
use PHPUnit\Framework\TestCase;

final class ChatLanguageDetectorTest extends TestCase
{
    public function testDetectsFrench(): void
    {
        self::assertSame('fr', ChatLanguageDetector::detect('Est-ce que je dois ouvrir un PER dans la tranche à 11 % ?'));
        self::assertSame('fr', ChatLanguageDetector::detect('Capitale de la France ?'));
        self::assertSame('fr', ChatLanguageDetector::detect('Quels sont les meilleurs isolants pour des combles en 2026 ?'));
    }

    public function testDetectsEnglish(): void
    {
        self::assertSame('en', ChatLanguageDetector::detect('What is the capital of France?'));
        self::assertSame('en', ChatLanguageDetector::detect('Should I open a retirement account when my tax bracket is 11%?'));
    }

    public function testDetectsOtherLanguages(): void
    {
        self::assertSame('de', ChatLanguageDetector::detect('Wie öffne ich ein Sparkonto in Deutschland?'));
        self::assertSame('es', ChatLanguageDetector::detect('¿Debo abrir un plan de pensiones en España?'));
    }

    public function testDefaultsToFrenchWhenNoSignal(): void
    {
        self::assertSame('fr', ChatLanguageDetector::detect(''));
        self::assertSame('fr', ChatLanguageDetector::detect('12345 ???'));
    }

    public function testNameAndSearxngMappings(): void
    {
        self::assertSame('français', ChatLanguageDetector::name('fr'));
        self::assertSame('anglais', ChatLanguageDetector::name('en'));
        self::assertSame('fr-FR', ChatLanguageDetector::searxng('fr'));
        self::assertSame('en-US', ChatLanguageDetector::searxng('en'));
        self::assertSame('de-DE', ChatLanguageDetector::searxng('de'));
        // Inconnu : repli francophone (tableau de bord en français).
        self::assertSame('fr-FR', ChatLanguageDetector::searxng('xx'));
        self::assertSame('xx', ChatLanguageDetector::name('xx'));
    }
}
