<?php

namespace App\Command;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Command to manually update air quality data from Open-Meteo API.
 * This can be useful for testing or immediate updates.
 */
#[AsCommand(
    name: 'app:air-quality:update',
    description: 'Update air quality data from Open-Meteo API',
)]
class AirQualityCommand extends Command
{
    public function __construct(
        private readonly KeyValueRepository $keyValueRepository,
        private readonly HttpClientInterface $httpClient,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Force update even if last update was recent')
            ->addOption('get', 'g', InputOption::VALUE_NONE, 'Show current air quality without updating')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('get')) {
            $airQuality = $this->keyValueRepository->getValue(KeyValueKey::AirQuality);
            if ($airQuality === null) {
                $io->error('No air quality data available');
                return Command::FAILURE;
            }

            $io->section('Current Air Quality');
            $io->listing([
                'Score: ' . ($airQuality['score'] ?? 'N/A'),
                'Status: ' . ($airQuality['status'] ?? 'N/A'),
                'AQI: ' . ($airQuality['aqi'] ?? 'N/A'),
                'AQI Level: ' . ($airQuality['aqi_level'] ?? 'N/A'),
                'PM2.5: ' . ($airQuality['pm25'] ?? 'N/A') . ' µg/m³',
                'PM10: ' . ($airQuality['pm10'] ?? 'N/A') . ' µg/m³',
                'Ozone: ' . ($airQuality['ozone'] ?? 'N/A') . ' µg/m³',
                'Last Updated: ' . ($airQuality['updated_at'] ?? 'N/A'),
            ]);

            return Command::SUCCESS;
        }

        $io->writeln('Fetching air quality data from Open-Meteo API...');
        $this->updateAirQuality($output);

        $airQuality = $this->keyValueRepository->getValue(KeyValueKey::AirQuality);
        if ($airQuality === null) {
            $io->error('Failed to fetch air quality data');
            return Command::FAILURE;
        }

        $io->success('Air quality data updated successfully');
        $io->writeln('');
        $io->section('Results');
        $io->listing([
            'Score: ' . ($airQuality['score'] ?? 'N/A'),
            'Status: ' . ($airQuality['status'] ?? 'N/A'),
            'AQI: ' . ($airQuality['aqi'] ?? 'N/A'),
            'AQI Level: ' . ($airQuality['aqi_level'] ?? 'N/A'),
            'PM2.5: ' . ($airQuality['pm25'] ?? 'N/A') . ' µg/m³',
            'PM10: ' . ($airQuality['pm10'] ?? 'N/A') . ' µg/m³',
            'Ozone: ' . ($airQuality['ozone'] ?? 'N/A') . ' µg/m³',
            'Last Updated: ' . ($airQuality['updated_at'] ?? 'N/A'),
        ]);

        return Command::SUCCESS;
    }

    private function updateAirQuality(OutputInterface $output): void
    {
        $url = 'https://air-quality-api.open-meteo.com/v1/air-quality?latitude=48.9374463&longitude=7.8842704&current=us_aqi,pm2_5,pm10,carbon_monoxide,ozone,no2,sulphur_dioxide&hourly=us_aqi,pm2_5,pm10,carbon_monoxide,ozone,no2,sulphur_dioxide';

        $response = $this->httpClient->request('GET', $url);
        $data = $response->toArray();

        $this->evaluateAirQualityAndStore($data);

        $output->writeln('');
        $output->writeln('Air quality data updated successfully.');
    }

    private function evaluateAirQualityAndStore(array $data): void
    {
        $current = $data['current'] ?? [];
        $hourly = $data['hourly'] ?? [];

        $currentHourIndex = max(0, count($hourly['time']) - 1);

        $pm25 = $current['pm2_5'] ?? null;
        $pm10 = $current['pm10'] ?? null;
        $o3 = $current['ozone'] ?? null;
        $no2 = $current['no2'] ?? null;
        $so2 = $current['sulphur_dioxide'] ?? null;
        $co = $current['carbon_monoxide'] ?? null;
        $usAqi = $current['us_aqi'] ?? null;

        $score = 10.0;

        if ($pm25 !== null) {
            if ($pm25 < 25) {
                $score += 0.5;
            } elseif ($pm25 < 50) {
                $score += 0.2;
            } else {
                $score = max($score - 3, 0);
            }
        }

        if ($pm10 !== null) {
            if ($pm10 < 30) {
                $score += 0.4;
            } elseif ($pm10 < 80) {
                $score += 0.1;
            } else {
                $score = max($score - 2, 0);
            }
        }

        if ($o3 !== null) {
            if ($o3 < 50) {
                $score += 0.3;
            } elseif ($o3 < 100) {
                $score += 0.1;
            } else {
                $score = max($score - 2, 0);
            }
        }

        if ($no2 !== null) {
            if ($no2 < 40) {
                $score += 0.2;
            } elseif ($no2 < 80) {
                $score += 0.1;
            } else {
                $score = max($score - 1, 0);
            }
        }

        if ($so2 !== null) {
            if ($so2 < 20) {
                $score += 0.2;
            } elseif ($so2 < 40) {
                $score += 0.1;
            } else {
                $score = max($score - 1, 0);
            }
        }

        if ($co !== null) {
            if ($co < 4) {
                $score += 0.2;
            } elseif ($co < 8) {
                $score += 0.1;
            } else {
                $score = max($score - 1, 0);
            }
        }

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

        $status = match(true) {
            $score >= 8.5 => 'Qualité excellente',
            $score >= 7.0 => 'Bonne qualité',
            $score >= 5.5 => 'Qualité moyenne',
            $score >= 3.5 => 'Qualité médiocre',
            $score >= 2.0 => 'Qualité faible',
            default => 'Mauvaise qualité',
        };

        $airQuality = [
            'score' => round($score, 1),
            'status' => $status,
            'aqi' => $usAqi,
            'aqi_level' => $aqiLevel,
            'pm25' => $pm25,
            'pm10' => $pm10,
            'ozone' => $o3,
            'updated_at' => $current['time'] ?? null,
        ];

        $this->keyValueRepository->setValue(KeyValueKey::AirQuality, $airQuality);
    }
}
