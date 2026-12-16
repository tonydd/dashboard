<?php

namespace App\Service\Solar;

/**
 * Modèle physique de ciel clair : énergie incidente quotidienne (kWh/m²) sur
 * un plan incliné, sans aucune dépendance externe — ni météo, ni I/O.
 *
 * Méthode : déclinaison de Spencer, pas d'angle horaire de 0.25° (1 minute),
 * irradiance globale horizontale de Haurwitz, fraction diffuse fixe de 20 %,
 * transposition isotrope vers le plan des modules. Le modèle n'est PAS censé
 * être absolu : son biais (optimisme estival notamment) est absorbé a
 * posteriori par le ratio empirique PR_clear de SolarForecastAdviceService.
 *
 * Piège connu : la correspondance angle/durée — $stepDeg degrés d'angle
 * horaire correspondent à $stepDeg / 15 heures. Une erreur ici produit des
 * chiffres 4× faux sans aucune erreur visible ; les ancres de test
 * (21/06 → 8.08, 21/12 → 3.48 kWh/m²/j) la détectent.
 */
final readonly class SolarClearSkyModel
{
    /** Coordonnées de la maison (repli quand OPENWEATHERMAP_LAT/LON valent 0). */
    private const HOME_LAT = 48.9374463;

    private const HOME_LON = 7.8842704;

    /** Pas d'intégration : 0.25° d'angle horaire = 1 minute. */
    private const STEP_DEGREES = 0.25;

    /** Irradiance globale horizontale ciel clair, Haurwitz (W/m²). */
    private const GSC_HAURWITZ = 1098;

    /** Fraction diffuse retenue pour le ciel clair. */
    private const DIFFUSE_FRACTION = 0.20;

    /** Marge d'horizon : on néglige les rayements rasants. */
    private const EXTRA_HORIZON_MARGIN = 0.01;

    private float $lat;

    private float $lon;

    public function __construct(
        float $lat,
        float $lon,
        private float $tilt,
        private int $azimuth,
    ) {
        if ($lat === 0.0 && $lon === 0.0) {
            $lat = self::HOME_LAT;
            $lon = self::HOME_LON;
        }
        $this->lat = $lat;
        $this->lon = $lon;
    }

    /**
     * Énergie ciel clair d'une journée sur le plan des modules, en
     * kWh/m²/jour (arrondi au Wh). À multiplier par le kWp installé pour
     * obtenir des kWh « par kWp ».
     */
    public function clearSkyKwhPerKwp(\DateTimeImmutable $day): float
    {
        $rad = M_PI / 180;
        $phi = $this->lat * $rad;
        $beta = $this->tilt * $rad;
        $gP = $this->azimuth * $rad;
        $delta = $this->declination((int) $day->format('z') + 1);

        $ws = acos(max(-1.0, min(1.0, -tan($phi) * tan($delta)))); // radians
        if ($ws <= 0.0) {
            return 0.0; // nuit polaire
        }

        $nE = sin($beta) * sin($gP);
        $nN = -sin($beta) * cos($gP);
        $nU = cos($beta);

        $steps = max(1, (int) round(($ws / $rad) * 2 / self::STEP_DEGREES));
        $stepDeg = (($ws / $rad) * 2) / $steps;
        $hoursPerStep = $stepDeg / 15; // 0.25° → 1/60 h

        $poa = 0.0;
        for ($i = 0; $i <= $steps; $i++) {
            $w = -$ws + $i * $stepDeg * $rad; // angle horaire (radians)
            [$ghi, $dni, $hd, $cosAoi] = $this->irradianceAt($w, $delta, $phi, $nE, $nN, $nU);
            if ($ghi <= 0.0) {
                continue;
            }
            $poa += (($dni * max(0.0, $cosAoi)) + $hd * (1 + cos($beta)) / 2) * $hoursPerStep / 1000;
        }

        return round($poa, 3);
    }

    /**
     * Heures de lever et de coucher solaires (étiquettes d'affichage seulement,
     * équation du temps ignorée : < 30 min d'erreur sur les libellés).
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public function sunriseSunset(\DateTimeImmutable $day): array
    {
        $rad = M_PI / 180;
        $phi = $this->lat * $rad;
        $delta = $this->declination((int) $day->format('z') + 1);
        $ws = acos(max(-1.0, min(1.0, -tan($phi) * tan($delta))));

        // Midi solaire local ≈ 12:00 + (15° − longitude) × 4 minutes.
        $noonSeconds = (int) round((12 + (15 - $this->lon) * 4 / 60) * 3600);
        // Demi-journée : ωs radians → heures (2π rad = 24 h) → secondes.
        $halfDaySeconds = (int) round(($ws / M_PI) * 12 * 3600);
        $tz = $day->getTimezone();
        $midnight = $day->setTimezone($tz)->setTime(0, 0, 0);

        return [
            $midnight->modify('+'.($noonSeconds - $halfDaySeconds).' seconds'),
            $midnight->modify('+'.($noonSeconds + $halfDaySeconds).' seconds'),
        ];
    }

    /** Déclinaison solaire de Spencer (radians) pour le jour de l'année $n. */
    private function declination(int $dayOfYear): float
    {
        $g = 2 * M_PI * ($dayOfYear - 1) / 365;

        return 0.006918 - 0.399912 * cos($g) + 0.070257 * sin($g) - 0.006758 * cos(2 * $g)
            + 0.000907 * sin(2 * $g) - 0.002697 * cos(3 * $g) + 0.00148 * sin(3 * $g);
    }

    /**
     * Composantes d'irradiance pour un angle horaire donné.
     *
     * @return array{0: float, 1: float, 2: float, 3: float} [GHI, DNI, diffuse horizontale, cosAOI]
     */
    private function irradianceAt(
        float $w,
        float $delta,
        float $phi,
        float $nE,
        float $nN,
        float $nU,
    ): array {
        $sE = -cos($delta) * sin($w);
        $sN = sin($delta) * cos($phi) - cos($delta) * sin($phi) * cos($w);
        $sU = sin($delta) * sin($phi) + cos($delta) * cos($phi) * cos($w);
        if ($sU <= self::EXTRA_HORIZON_MARGIN) {
            return [0.0, 0.0, 0.0, 0.0];
        }
        $ghi = self::GSC_HAURWITZ * $sU * exp(-0.057 / $sU);
        $dni = ((1 - self::DIFFUSE_FRACTION) * $ghi) / $sU;
        $hd = self::DIFFUSE_FRACTION * $ghi;
        $cosAoi = $sE * $nE + $sN * $nN + $sU * $nU;

        return [$ghi, $dni, $hd, $cosAoi];
    }
}