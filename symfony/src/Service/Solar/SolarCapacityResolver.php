<?php

namespace App\Service\Solar;

use App\Repository\SolarStatRepository;

/**
 * Résolution de la puissance crête (kWp) de l'installation : valeur forcée
 * via SOLAR_FORECAST_KWP, sinon estimation depuis la puissance AC maximale
 * jamais relevée par le collecteur (au pic de production, la puissance AC
 * approche la puissance crête DC).
 *
 * Partagée par SolarForecastService (repli forecast.solar) et
 * SolarForecastAdviceService (prévision journalière) pour que les deux
 * prévisions ne puissent pas diverger sur la taille de l'installation.
 */
final readonly class SolarCapacityResolver
{
    /** kWp minimal retenu par l'estimation : évite un plancher absurde. */
    public const MIN_KWP = 0.5;

    /** Pas d'arrondi de l'estimation kWp (0.25 kWp). */
    public const KWP_STEP = 0.25;

    public function __construct(
        private SolarStatRepository $solarStats,
        private string $solarForecastKwp,
    ) {
    }

    /**
     * @return array{kwp: float, estimated: bool}
     */
    public function resolve(): array
    {
        $value = trim($this->solarForecastKwp);
        if ($value !== '' && (float) $value > 0) {
            return ['kwp' => (float) $value, 'estimated' => false];
        }

        $maxWatts = $this->solarStats->findMaxProduction();
        if ($maxWatts <= 0) {
            return ['kwp' => self::MIN_KWP, 'estimated' => true];
        }

        // Arrondi au pas supérieur (marge pour un pic manqué par la collecte),
        // plancher MIN_KWP.
        return [
            'kwp' => max(self::MIN_KWP, ceil(($maxWatts / 1000) / self::KWP_STEP) * self::KWP_STEP),
            'estimated' => true,
        ];
    }
}