<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Repository\SolarStatRepository;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Prévision de production solaire via l'API publique forecast.solar (gratuite,
 * sans clé). Appelée par le scheduler (SolarForecastHandler) et lue par le
 * dashboard, l'API et les outils du chat (ChatHomeToolsService).
 *
 * Paramètres de l'installation : inclinaison (°) et azimut (°, 0 = plein sud)
 * configurables via SOLAR_FORECAST_DECLINATION / SOLAR_FORECAST_AZIMUT. La
 * puissance crête (kWp) est soit forcée via SOLAR_FORECAST_KWP, soit estimée
 * depuis la production maximale jamais relevée par le collecteur Tuya
 * (SolarStatRepository) — la puissance AC de pointe approche la puissance
 * crête DC au pic de production.
 *
 * Le résultat est stocké dans KeyValue (SolarForecast) : date -> Wh attendus,
 * pic prévu et paramètres utilisés.
 */
final readonly class SolarForecastService
{
    private const API_BASE = 'https://api.forecast.solar/estimate';
    private const TIMEOUT_SECONDS = 20;

    /** kWp minimal retenu par l'estimation : évite un plancher absurde. */
    private const MIN_KWP = 0.5;

    /** Pas d'arrondi de l'estimation kWp (0.25 kWp). */
    private const KWP_STEP = 0.25;

    /** Coordonnées de la maison, mêmes que AirQualityService (repli). */
    private const HOME_LAT = 48.9374463;

    private const HOME_LON = 7.8842704;

    public function __construct(
        private HttpClientInterface $httpClient,
        private KeyValueRepository $keyValues,
        private SolarStatRepository $solarStats,
        private LoggerInterface $logger,
        private string $openWeatherLat,
        private string $openWeatherLon,
        private float $solarForecastDeclination,
        private int $solarForecastAzimuth,
        private string $solarForecastKwp,
    ) {
    }

    public function update(): void
    {
        $kwp = $this->configuredKwp();
        $estimated = false;
        if ($kwp === null) {
            $kwp = $this->estimateKwp();
            $estimated = true;
        }
        $declination = $this->solarForecastDeclination;
        $azimuth = $this->solarForecastAzimuth;
        [$lat, $lon] = $this->coordinates();

        try {
            $response = $this->httpClient->request('GET', sprintf(
                '%s/%F/%F/%F/%d/%F',
                self::API_BASE,
                $lat,
                $lon,
                $declination,
                $azimuth,
                $kwp,
            ), [
                'timeout' => self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            $data = $response->toArray();
        } catch (ExceptionInterface $e) {
            $this->logger->error('Solar forecast request failed.', ['exception' => $e->getMessage()]);
            $this->markUnavailable();

            return;
        }
        if ($status !== 200 || !is_array($data['result'] ?? null)) {
            $this->logger->error('Solar forecast response invalid.', ['status' => $status]);
            $this->markUnavailable();

            return;
        }

        $value = $this->parseResult($data['result']);
        if ($value === null) {
            $this->logger->error('Solar forecast payload missing watt_hours_day/watt_hours_period.');
            $this->markUnavailable();

            return;
        }

        $this->keyValues->setValue(KeyValueKey::SolarForecast, [
            'ts' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'available' => true,
            'daily' => $value['daily'],
            'peakWatts' => $value['peakWatts'],
            'peakHour' => $value['peakHour'],
            'params' => [
                'declination' => $declination,
                'azimuth' => $azimuth,
                'kwp' => $kwp,
                'kwpEstimated' => $estimated,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $result
     * @return array{daily: array<string, float>, peakWatts: ?float, peakHour: ?string}|null
     */
    private function parseResult(array $result): ?array
    {
        $start = is_string($result['period']['start'] ?? null) ? $result['period']['start'] : null;
        $startAt = $start !== null ? \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $start) : false;
        $startAt = $startAt instanceof \DateTimeImmutable ? $startAt : null;

        $daily = [];
        $rawDaily = $result['watt_hours_day'] ?? null;
        if (is_array($rawDaily) && $rawDaily !== []) {
            if (array_is_list($rawDaily) && $startAt !== null) {
                // Forme liste : une valeur Wh par jour à partir de la date de début.
                foreach (array_values($rawDaily) as $i => $wh) {
                    if (is_numeric($wh)) {
                        $daily[$startAt->modify('+'.((int) $i).' days')->format('Y-m-d')] = (float) $wh;
                    }
                }
            } else {
                // Forme dictionnaire : clés « YYYY-MM-DD » ou « YYYY-MM-DD HH:MM:SS ».
                foreach ($rawDaily as $key => $wh) {
                    if (!is_numeric($wh) || !is_string($key)) {
                        continue;
                    }
                    $date = substr($key, 0, 10);
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                        continue;
                    }
                    $daily[$date] = (float) $wh;
                }
            }
        }
        if ($daily === [] && is_array($result['watt_hours_period'] ?? null)) {
            // Repli : sommer les Wh horaires par date.
            foreach (array_values($result['watt_hours_period']) as $i => $wh) {
                if (!is_numeric($wh)) {
                    continue;
                }
                $date = $startAt !== null
                    ? $startAt->modify('+'.((int) $i).' hours')->format('Y-m-d')
                    : 'day_'.intdiv((int) $i, 24);
                $daily[$date] = ($daily[$date] ?? 0.0) + (float) $wh;
            }
        }
        if ($daily === []) {
            return null;
        }
        ksort($daily);

        $peakWatts = null;
        $peakHour = null;
        $watts = $result['watts'] ?? null;
        if (is_array($watts) && $watts !== []) {
            if (array_is_list($watts) && $startAt !== null) {
                // Forme liste : un W par heure à partir du début de période.
                $bestIndex = null;
                foreach (array_values($watts) as $i => $w) {
                    if (is_numeric($w) && ($bestIndex === null || (float) $w > (float) $watts[$bestIndex])) {
                        $bestIndex = $i;
                    }
                }
                if ($bestIndex !== null && (float) $watts[$bestIndex] > 0) {
                    $peakWatts = (float) $watts[$bestIndex];
                    $peakHour = $startAt
                        ->setTimezone(new \DateTimeZone('Europe/Paris'))
                        ->modify('+'.((int) $bestIndex).' hours')
                        ->format('H\hi');
                }
            } else {
                // Forme réelle de l'API (v2) : dictionnaire « YYYY-MM-DD HH:MM:SS » -> W,
                // horodatages en heure locale de l'installation.
                $bestKey = null;
                $best = 0;
                foreach ($watts as $ts => $w) {
                    if (is_numeric($w) && (float) $w > $best) {
                        $best = (float) $w;
                        $bestKey = is_string($ts) ? $ts : null;
                    }
                }
                $peakAt = $bestKey !== null
                    ? \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $bestKey, new \DateTimeZone('Europe/Paris'))
                    : false;
                if ($best > 0 && $peakAt instanceof \DateTimeImmutable) {
                    $peakWatts = $best;
                    $peakHour = $peakAt->format('H\hi');
                }
            }
        }

        return ['daily' => $daily, 'peakWatts' => $peakWatts, 'peakHour' => $peakHour];
    }

    /**
     * Coordonnées de l'installation : celles de la météo (OPENWEATHERMAP_LAT/
     * LON) si elles sont réellement configurées, sinon les coordonnées de la
     * maison (mêmes que AirQualityService) — l'env de test local n'a pas de
     * coordonnées météo et forecast.solar refuse la latitude 0.
     *
     * @return array{0: float, 1: float}
     */
    private function coordinates(): array
    {
        $lat = (float) $this->openWeatherLat;
        $lon = (float) $this->openWeatherLon;
        if ($lat === 0.0 && $lon === 0.0) {
            return [self::HOME_LAT, self::HOME_LON];
        }

        return [$lat, $lon];
    }

    /**
     * kWp forcé par configuration (SOLAR_FORECAST_KWP), null sinon (estimation).
     */
    private function configuredKwp(): ?float
    {
        $value = trim($this->solarForecastKwp);
        if ($value === '' || (float) $value <= 0) {
            return null;
        }

        return (float) $value;
    }

    /**
     * Estimation depuis le relevé Tuya : la puissance AC maximale observée
     * approche la puissance crête DC. Arrondie au pas supérieur (marge pour un
     * pic manqué par la collecte), plancher MIN_KWP.
     */
    private function estimateKwp(): float
    {
        $maxWatts = $this->solarStats->findMaxProduction();
        if ($maxWatts <= 0) {
            return self::MIN_KWP;
        }

        return max(self::MIN_KWP, ceil(($maxWatts / 1000) / self::KWP_STEP) * self::KWP_STEP);
    }

    public function markUnavailable(): void
    {
        $current = $this->keyValues->getValue(KeyValueKey::SolarForecast);
        if (is_array($current) && ($current['available'] ?? null) === false) {
            return;
        }

        $this->keyValues->setValue(KeyValueKey::SolarForecast, [
            'ts' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'available' => false,
        ]);
    }
}
