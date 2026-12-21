<?php

namespace App\Tests\Service;

use App\Service\WaterHeaterLevel;
use PHPUnit\Framework\TestCase;

final class WaterHeaterLevelTest extends TestCase
{
    public function testHeatPercentUsesMeasuredAndTargetTemperatures(): void
    {
        self::assertSame(59, WaterHeaterLevel::heatPercent(38.5, 50.0));
        self::assertSame(38, WaterHeaterLevel::heatPercent(32.5, 50.0));
        self::assertSame(100, WaterHeaterLevel::heatPercent(50.0, 50.0));
    }

    public function testHeatPercentIsClampedToTheDisplayRange(): void
    {
        self::assertSame(100, WaterHeaterLevel::heatPercent(65.0, 50.0));
        self::assertSame(0, WaterHeaterLevel::heatPercent(22.0, 50.0));
        self::assertSame(0, WaterHeaterLevel::heatPercent(15.0, 50.0));
        self::assertSame(0, WaterHeaterLevel::heatPercent(10.0, 50.0));
    }

    public function testHeatPercentHandlesMissingTemperatures(): void
    {
        self::assertNull(WaterHeaterLevel::heatPercent(null, 50.0));
        self::assertSame(59, WaterHeaterLevel::heatPercent(38.5, null));
        self::assertNull(WaterHeaterLevel::heatPercent(38.5, 22.0));
        self::assertNull(WaterHeaterLevel::heatPercent(38.5, 10.0));
    }

    public function testWithHeatPercentEnrichesLegacyReadingsWithoutInventingATarget(): void
    {
        $legacy = WaterHeaterLevel::withHeatPercent([
            'waterTemperature' => 38.4,
            'available40Degrees' => 0,
        ]);

        self::assertSame(59, $legacy['heatPercent']);
        self::assertArrayNotHasKey('targetTemperature', $legacy);

        $existing = WaterHeaterLevel::withHeatPercent([
            'waterTemperature' => 38.4,
            'heatPercent' => 12,
        ]);
        self::assertSame(12, $existing['heatPercent']);

        $missingTemperature = WaterHeaterLevel::withHeatPercent([]);
        self::assertArrayNotHasKey('heatPercent', $missingTemperature);
    }
}
