<?php

namespace App\Tests\Service;

use App\Service\WaterHeaterLevel;
use PHPUnit\Framework\TestCase;

final class WaterHeaterLevelTest extends TestCase
{
    public function testHeatPercentUsesMeasuredAndTargetTemperatures(): void
    {
        self::assertSame(67, WaterHeaterLevel::heatPercent(38.5, 50.0));
        self::assertSame(50, WaterHeaterLevel::heatPercent(32.5, 50.0));
        self::assertSame(100, WaterHeaterLevel::heatPercent(50.0, 50.0));
    }

    public function testHeatPercentIsClampedToTheDisplayRange(): void
    {
        self::assertSame(100, WaterHeaterLevel::heatPercent(65.0, 50.0));
        self::assertSame(0, WaterHeaterLevel::heatPercent(15.0, 50.0));
        self::assertSame(0, WaterHeaterLevel::heatPercent(10.0, 50.0));
    }

    public function testHeatPercentHandlesMissingTemperatures(): void
    {
        self::assertNull(WaterHeaterLevel::heatPercent(null, 50.0));
        self::assertSame(67, WaterHeaterLevel::heatPercent(38.5, null));
        self::assertNull(WaterHeaterLevel::heatPercent(38.5, 15.0));
        self::assertNull(WaterHeaterLevel::heatPercent(38.5, 10.0));
    }
}
