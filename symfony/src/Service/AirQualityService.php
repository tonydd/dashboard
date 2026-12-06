<?php

namespace App\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Service for fetching and evaluating air quality data from Open-Meteo API.
 * Air quality is evaluated based on pollutants: PM2.5, PM10, CO, O3, NO2, SO2.
 */
final readonly class AirQualityService
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly KeyValueRepository $keyValueRepository,
    ) {
    }

    public function update(): void
    {
        $url = 'https://air-quality-api.open-meteo.com/v1/air-quality?latitude=48.9374463&longitude=7.8842704&current=us_aqi,pm2_5,pm10,carbon_monoxide,ozone,nitrogen_dioxide,sulphur_dioxide&hourly=us_aqi,pm2_5,pm10,carbon_monoxide,ozone,nitrogen_dioxide,sulphur_dioxide';

        $response = $this->httpClient->request('GET', $url);
        $content = $response->toArray();

        $airQuality = $this->evaluateAirQuality($content);
        $this->keyValueRepository->setValue(KeyValueKey::AirQuality, $airQuality);
    }

    private function evaluateAirQuality(array $data): array
    {
        // Extract current conditions (most recent)
        $current = $data['current'] ?? [];
        $hourly = $data['hourly'] ?? [];
        
        // Get current values from the last hour
        $hourlyTime = $hourly['time'] ?? [];
        $currentHourIndex = $hourlyTime ? count($hourlyTime) - 1 : 0;
        
        // Get pollutant values
        $pm25 = $current['pm2_5'] ?? null;
        $pm10 = $current['pm10'] ?? null;
        $o3 = $current['ozone'] ?? null;
        $no2 = $current['nitrogen_dioxide'] ?? null;
        $so2 = $current['sulphur_dioxide'] ?? null;
        $co = $current['carbon_monoxide'] ?? null;
        $usAqi = $current['us_aqi'] ?? null;
        
        // Calculate score (0-10) based on pollutant levels
        $score = 10.0;
        
        // PM2.5 threshold (µg/m³) - WHO guideline: < 25 good, < 50 moderate, > 50 unhealthy
        if ($pm25 !== null) {
            if ($pm25 < 25) {
                $score += 0.5; // Good
            } elseif ($pm25 < 50) {
                $score += 0.2; // Moderate
            } else {
                $score = max($score - 3, 0); // Unhealthy
            }
        }
        
        // PM10 threshold (µg/m³)
        if ($pm10 !== null) {
            if ($pm10 < 30) {
                $score += 0.4;
            } elseif ($pm10 < 80) {
                $score += 0.1;
            } else {
                $score = max($score - 2, 0);
            }
        }
        
        // Ozone threshold (µg/m³)
        if ($o3 !== null) {
            if ($o3 < 50) {
                $score += 0.3;
            } elseif ($o3 < 100) {
                $score += 0.1;
            } else {
                $score = max($score - 2, 0);
            }
        }
        
        // NO2 threshold (µg/m³)
        if ($no2 !== null) {
            if ($no2 < 40) {
                $score += 0.2;
            } elseif ($no2 < 80) {
                $score += 0.1;
            } else {
                $score = max($score - 1, 0);
            }
        }
        
        // SO2 threshold (µg/m³)
        if ($so2 !== null) {
            if ($so2 < 20) {
                $score += 0.2;
            } elseif ($so2 < 40) {
                $score += 0.1;
            } else {
                $score = max($score - 1, 0);
            }
        }
        
        // CO threshold (mg/m³) - WHO guideline: < 4 good
        if ($co !== null) {
            if ($co < 4) {
                $score += 0.2;
            } elseif ($co < 8) {
                $score += 0.1;
            } else {
                $score = max($score - 1, 0);
            }
        }
        
        // US AQI reference (0-500 scale)
        $aqiLevel = 'good';
        if ($usAqi !== null) {
            if ($usAqi < 50) {
                $aqiLevel = 'good';
            } elseif ($usAqi < 100) {
                $aqiLevel = 'moderate';
            } elseif ($usAqi < 150) {
                $aqiLevel = 'unhealthy_sensitive';
            } elseif ($usAqi < 200) {
                $aqiLevel = 'unhealthy';
            } elseif ($usAqi < 300) {
                $aqiLevel = 'very_unhealthy';
            } else {
                $aqiLevel = 'hazardous';
            }
        }
        
        // Cap score to maximum of 10
        $score = min($score, 10.0);

        // Determine status based on score
        $status = match(true) {
            $score >= 8.5 => 'Qualité excellente',
            $score >= 7.0 => 'Bonne qualité',
            $score >= 5.5 => 'Qualité moyenne',
            $score >= 3.5 => 'Qualité médiocre',
            $score >= 2.0 => 'Qualité faible',
            default => 'Mauvaise qualité',
        };
        
        return [
            'score' => round($score, 1),
            'status' => $status,
            'aqi' => $usAqi,
            'aqi_level' => $aqiLevel,
            'pm25' => $pm25,
            'pm10' => $pm10,
            'ozone' => $o3,
            'updated_at' => $current['time'] ?? null,
        ];
    }

    /**
     * Get current air quality without updating.
     */
    public function get(): ?array
    {
        return $this->keyValueRepository->getValue(KeyValueKey::AirQuality);
    }

    /**
     * Get snapshot with timestamp.
     */
    public function getSnapshot(): ?array
    {
        $value = $this->keyValueRepository->getValue(KeyValueKey::AirQuality);
        return $value ? [
            'value' => $value,
            'updated_at' => $this->keyValueRepository->getUpdatedAt(KeyValueKey::AirQuality),
        ] : null;
    }
}
