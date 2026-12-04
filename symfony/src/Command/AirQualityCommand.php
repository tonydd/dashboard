<?php

namespace App\Command;

use App\Service\AirQualityService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Command to manually update air quality data from Open-Meteo API.
 */
#[AsCommand(
    name: 'app:air-quality:update',
    description: 'Update air quality data from Open-Meteo API',
)]
class AirQualityCommand extends Command
{
    public function __construct(
        private readonly AirQualityService $airQualityService,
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
            $airQuality = $this->airQualityService->get();
            if ($airQuality === null) {
                $io->error('No air quality data available');
                return Command::FAILURE;
            }

            $io->section('Current Air Quality');
            $io->listing($this->formatListing($airQuality));

            return Command::SUCCESS;
        }

        $io->writeln('Fetching air quality data from Open-Meteo API...');
        $this->airQualityService->update();

        $airQuality = $this->airQualityService->get();
        if ($airQuality === null) {
            $io->error('Failed to fetch air quality data');
            return Command::FAILURE;
        }

        $io->success('Air quality data updated successfully');
        $io->writeln('');
        $io->section('Results');
        $io->listing($this->formatListing($airQuality));

        return Command::SUCCESS;
    }

    /** @param array<string, mixed> $airQuality */
    private function formatListing(array $airQuality): array
    {
        return [
            'Score: ' . ($airQuality['score'] ?? 'N/A'),
            'Status: ' . ($airQuality['status'] ?? 'N/A'),
            'AQI: ' . ($airQuality['aqi'] ?? 'N/A'),
            'AQI Level: ' . ($airQuality['aqi_level'] ?? 'N/A'),
            'PM2.5: ' . ($airQuality['pm25'] ?? 'N/A') . ' µg/m³',
            'PM10: ' . ($airQuality['pm10'] ?? 'N/A') . ' µg/m³',
            'Ozone: ' . ($airQuality['ozone'] ?? 'N/A') . ' µg/m³',
            'Last Updated: ' . ($airQuality['updated_at'] ?? 'N/A'),
        ];
    }
}
