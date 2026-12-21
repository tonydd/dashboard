<?php

namespace App\Tests\Entity;

use App\Entity\WaterHeaterStat;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

final class WaterHeaterStatTest extends TestCase
{
    public function testHeatPercentIsComputedFromCurrentTemperatures(): void
    {
        $stat = new WaterHeaterStat();
        $stat->setWaterTemperature(38.5);
        $stat->setTargetTemperature(50.0);
        $stat->setBottomTemperature(31.0);

        self::assertSame(43, $stat->getHeatPercent());
        self::assertSame(50.0, $stat->getTargetTemperature());
        self::assertSame(31.0, $stat->getBottomTemperature());
    }

    public function testHeatPercentUsesDefaultTargetAndHandlesMissingTemperature(): void
    {
        $stat = new WaterHeaterStat();
        $stat->setWaterTemperature(38.5);

        self::assertSame(43, $stat->getHeatPercent());

        $stat->setWaterTemperature(null);

        self::assertNull($stat->getHeatPercent());
    }

    public function testNormalizerExposesComputedHeatPercent(): void
    {
        $stat = new WaterHeaterStat();
        $stat->setWaterTemperature(38.5);
        $stat->setTargetTemperature(50.0);

        $normalized = (new ObjectNormalizer())->normalize($stat);

        self::assertIsArray($normalized);
        self::assertSame(43, $normalized['heatPercent']);
        self::assertSame(50.0, $normalized['targetTemperature']);
        self::assertNull($normalized['bottomTemperature']);
    }
}
