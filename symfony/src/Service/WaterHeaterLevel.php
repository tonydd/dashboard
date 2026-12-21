<?php

namespace App\Service;

final class WaterHeaterLevel
{
    public const COLD_REFERENCE_C = 22.0;
    public const DEFAULT_TARGET_C = 50.0;

    public static function heatPercent(?float $middleTemp, ?float $targetTemp): ?int
    {
        if ($middleTemp === null) {
            return null;
        }

        $target = $targetTemp ?? self::DEFAULT_TARGET_C;
        if ($target <= self::COLD_REFERENCE_C) {
            return null;
        }

        $percent = (int) round(
            ($middleTemp - self::COLD_REFERENCE_C) / ($target - self::COLD_REFERENCE_C) * 100,
        );

        return max(0, min(100, $percent));
    }

    public static function withHeatPercent(array $data): array
    {
        if (is_numeric($data['heatPercent'] ?? null) || !is_numeric($data['waterTemperature'] ?? null)) {
            return $data;
        }

        $data['heatPercent'] = self::heatPercent(
            (float) $data['waterTemperature'],
            is_numeric($data['targetTemperature'] ?? null) ? (float) $data['targetTemperature'] : null,
        );

        return $data;
    }
}
