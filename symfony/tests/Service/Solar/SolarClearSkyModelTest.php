<?php

namespace App\Tests\Service\Solar;

use App\Service\Solar\SolarClearSkyModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SolarClearSkyModelTest extends TestCase
{
    private const LAT = 48.9374463;

    private const LON = 7.8842704;

    private function model(float $tilt = 35.0, int $azimuth = 0): SolarClearSkyModel
    {
        return new SolarClearSkyModel(self::LAT, self::LON, $tilt, $azimuth);
    }

    public static function anchorProvider(): array
    {
        // Valeurs recomputées depuis la formule (Spencer + Haurwitz + transposition
        // isotrope) : voir docs/SOLAR_FORECAST.md.
        return [
            '21 juin' => ['2026-06-21', 8.08],
            '21 décembre' => ['2026-12-21', 3.48],
            '20 mars' => ['2026-03-20', 6.56],
        ];
    }

    #[DataProvider('anchorProvider')]
    public function testAnchorsWithinFivePercent(string $date, float $expected): void
    {
        $value = $this->model()->clearSkyKwhPerKwp(new \DateTimeImmutable($date));
        $this->assertEqualsWithDelta($expected, $value, 0.05 * $expected, "Ancre {$date} : {$value}");
    }

    /**
     * Invariant fort contre le piège angle/durée (le seul qui produit des
     * chiffres 4× faux sans erreur visible) : à tilt 0, le POA se réduit au GHI,
     * donc l'intégrale doit valoir l'intégrale GHI recalculée indépendamment.
     */
    public function testTiltZeroEqualsIndependentlyComputedGhi(): void
    {
        $day = new \DateTimeImmutable('2026-06-21');
        $rad = M_PI / 180;
        $phi = self::LAT * $rad;
        $n = (int) $day->format('z') + 1;
        $g = 2 * M_PI * ($n - 1) / 365;
        $delta = 0.006918 - 0.399912 * cos($g) + 0.070257 * sin($g) - 0.006758 * cos(2 * $g)
            + 0.000907 * sin(2 * $g) - 0.002697 * cos(3 * $g) + 0.00148 * sin(3 * $g);
        $ws = acos(max(-1.0, min(1.0, -tan($phi) * tan($delta))));

        $steps = max(1, (int) round(($ws / $rad) * 2 / 0.25));
        $stepDeg = (($ws / $rad) * 2) / $steps;
        $hoursPerStep = $stepDeg / 15;
        $ghi = 0.0;
        for ($i = 0; $i <= $steps; $i++) {
            $w = -$ws + $i * $stepDeg * $rad;
            $sU = sin($delta) * sin($phi) + cos($delta) * cos($phi) * cos($w);
            if ($sU <= 0.01) {
                continue;
            }
            $ghi += 1098 * $sU * exp(-0.057 / $sU) * $hoursPerStep / 1000;
        }

        $modelValue = $this->model(0.0)->clearSkyKwhPerKwp($day);
        $this->assertEqualsWithDelta($ghi, $modelValue, 0.005 * $ghi, 'tilt 0 doit valoir le GHI intégré');
    }

    public static function dayLengthProvider(): array
    {
        return [
            '21 juin' => ['2026-06-21', 15.98],
            '21 décembre' => ['2026-12-21', 8.02],
        ];
    }

    #[DataProvider('dayLengthProvider')]
    public function testDayLengths(string $date, float $expectedHours): void
    {
        $day = new \DateTimeImmutable($date.'T00:00:00', new \DateTimeZone('Europe/Paris'));
        [$rise, $set] = $this->model()->sunriseSunset($day);
        $hours = ($set->getTimestamp() - $rise->getTimestamp()) / 3600;
        $this->assertEqualsWithDelta($expectedHours, $hours, 0.05, "Longueur du jour {$date} : {$hours} h");
    }

    public function testWinterBeforeSpringBeforeSummer(): void
    {
        $jan = $this->model()->clearSkyKwhPerKwp(new \DateTimeImmutable('2026-01-15'));
        $mar = $this->model()->clearSkyKwhPerKwp(new \DateTimeImmutable('2026-03-20'));
        $jun = $this->model()->clearSkyKwhPerKwp(new \DateTimeImmutable('2026-06-21'));
        $this->assertLessThan($mar, $jan);
        $this->assertLessThan($jun, $mar);
    }

    public function testFallsBackToHomeCoordinatesWhenUnset(): void
    {
        $unset = new SolarClearSkyModel(0.0, 0.0, 35.0, 0);
        $home = new SolarClearSkyModel(self::LAT, self::LON, 35.0, 0);
        $day = new \DateTimeImmutable('2026-06-21');
        $this->assertSame($home->clearSkyKwhPerKwp($day), $unset->clearSkyKwhPerKwp($day));
    }
}