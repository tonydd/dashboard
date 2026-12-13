<?php

namespace App\Tests\Service\Chat;

use App\Service\Chat\ChatGenerationCancellation;
use PHPUnit\Framework\TestCase;

final class ChatGenerationCancellationTest extends TestCase
{
    public function testUnarmedNeverAbortsAndNeverProbes(): void
    {
        $calls = 0;
        $cancellation = new ChatGenerationCancellation();
        // Même armée avec une sonde qui compte, arm(null) ne doit rien interroger.
        $cancellation->arm(static function () use (&$calls): bool {
            ++$calls;

            return true;
        });
        $cancellation->arm(null);

        self::assertFalse($cancellation->shouldAbort());
        self::assertFalse($cancellation->probeNow());
        self::assertFalse($cancellation->shouldAbort());
        self::assertSame(0, $calls, 'Sans sonde, aucun appel au probe.');
    }

    public function testProbeNowIsNotThrottled(): void
    {
        $calls = 0;
        $stop = false;
        $cancellation = new ChatGenerationCancellation();
        $cancellation->arm(static function () use (&$calls, &$stop): bool {
            ++$calls;

            return $stop;
        });

        self::assertFalse($cancellation->probeNow());
        self::assertFalse($cancellation->probeNow());
        self::assertSame(2, $calls, 'probeNow() interroge la sonde à chaque appel.');

        // La sonde change d'avis entre deux appels consécutifs : le premier
        // appel reflète immédiatement le nouvel état, sans lissage.
        $stop = true;
        self::assertTrue($cancellation->probeNow());
        self::assertSame(3, $calls);

        // Une fois vrai, l'état reste vrai (court-circuit aborted) : le second
        // appel retourne vrai sans rappeler la sonde.
        self::assertTrue($cancellation->probeNow());
        self::assertSame(3, $calls);
    }

    public function testShouldAbortIsThrottledByTime(): void
    {
        $calls = 0;
        $cancellation = new ChatGenerationCancellation();
        $cancellation->arm(static function () use (&$calls): bool {
            ++$calls;

            return false;
        });

        self::assertFalse($cancellation->shouldAbort());
        self::assertSame(1, $calls, 'Premier appel : lastCheckAt vaut 0, la sonde est interrogée.');

        // Deux appels dos à dos : l'intervalle minimal (0,5 s) n'est pas écoulé,
        // la seconde interrogation ne relit pas la sonde.
        self::assertFalse($cancellation->shouldAbort());
        self::assertSame(1, $calls, 'La sonde est interrogée au plus une fois par intervalle.');
    }

    public function testShouldAbortIsThrottledByChunkCount(): void
    {
        $calls = 0;
        $cancellation = new ChatGenerationCancellation();
        $cancellation->arm(static function () use (&$calls): bool {
            ++$calls;

            return false;
        });

        // 16 morceaux reçus dans le même instant : la limite de temps bloque
        // encore (le compteur de morceaux est incrémenté avant le test), puis
        // le 17e appel atteint la limite par nombre de morceaux et force une
        // seconde interrogation malgré l'intervalle de temps non écoulé.
        for ($i = 0; $i < 16; ++$i) {
            $cancellation->shouldAbort();
        }
        self::assertSame(1, $calls, 'Le compteur de morceaux est incrémenté avant le test : encore bloqué.');
        $cancellation->shouldAbort();
        self::assertSame(2, $calls, 'La limite par nombre de morceaux force une interrogation au même instant.');
    }

    public function testOnceAbortedItStaysAbortedWithoutProbingAgain(): void
    {
        $calls = 0;
        $stop = true;
        $cancellation = new ChatGenerationCancellation();
        $cancellation->arm(static function () use (&$calls, &$stop): bool {
            ++$calls;

            return $stop;
        });

        self::assertTrue($cancellation->shouldAbort());
        self::assertSame(1, $calls);

        // Même si la sonde redeviendrait fausse, l'annulation détectée reste
        // vraie jusqu'au désarmement, et la sonde n'est plus appelée.
        $stop = false;
        self::assertTrue($cancellation->shouldAbort());
        self::assertTrue($cancellation->probeNow());
        self::assertSame(1, $calls, 'Une fois annulée, la sonde n\'est plus interrogée.');
    }

    public function testDisarmResetsEverything(): void
    {
        $calls = 0;
        $stop = true;
        $cancellation = new ChatGenerationCancellation();
        $cancellation->arm(static function () use (&$calls, &$stop): bool {
            ++$calls;

            return $stop;
        });
        self::assertTrue($cancellation->shouldAbort());

        $cancellation->disarm();
        self::assertFalse($cancellation->shouldAbort(), 'Désarmée : plus d\'annulation.');
        self::assertFalse($cancellation->probeNow());
        self::assertSame(1, $calls);

        // Rearmée avec une sonde fausse : état propre, plus d'annulation.
        $stop = false;
        $cancellation->arm(static function () use (&$calls, &$stop): bool {
            ++$calls;

            return $stop;
        });
        self::assertFalse($cancellation->shouldAbort());
        self::assertSame(2, $calls);
    }
}
