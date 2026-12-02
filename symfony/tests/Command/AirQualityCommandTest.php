<?php

namespace App\Tests\Command;

use App\Command\AirQualityCommand;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\AirQualityService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class AirQualityCommandTest extends TestCase
{
    public function testExecuteWithGetOption(): void
    {
        $service = $this->createMock(AirQualityService::class);
        $service->expects(self::once())
            ->method('get')
            ->willReturn([
                'score' => 8.5,
                'status' => 'Bonne qualité',
                'aqi' => 75,
                'aqi_level' => 'moderate',
                'pm25' => 30,
                'pm10' => 45,
                'ozone' => 60,
                'updated_at' => '2026-12-02T18:00:00+00:00',
            ]);

        $repository = $this->createMock(KeyValueRepository::class);

        $command = new AirQualityCommand($service, $repository);
        $tester = new CommandTester($command);
        $tester->execute([
            '--get' => true,
        ]);

        $output = $tester->getDisplay();
        self::assertStringContainsString('Score:', $output);
        self::assertStringContainsString('8.5', $output);
        self::assertStringContainsString('Status:', $output);
        self::assertStringContainsString('Bonne qualité', $output);
    }

    public function testExecuteWithForceOption(): void
    {
        $service = $this->createMock(AirQualityService::class);
        $service->expects(self::once())
            ->method('update')
            ->willReturn();

        $repository = $this->createMock(KeyValueRepository::class);

        $command = new AirQualityCommand($service, $repository);
        $tester = new CommandTester($command);
        $tester->execute([
            '--force' => true,
        ]);

        $output = $tester->getDisplay();
        self::assertStringContainsString('updated successfully', $output);
    }

    public function testExecuteWithoutOptionsUpdatesData(): void
    {
        $service = $this->createMock(AirQualityService::class);
        $service->expects(self::once())
            ->method('update')
            ->willReturn();

        $repository = $this->createMock(KeyValueRepository::class);

        $command = new AirQualityCommand($service, $repository);
        $tester = new CommandTester($command);
        $tester->execute([]);

        $output = $tester->getDisplay();
        self::assertStringContainsString('updated successfully', $output);
    }

    public function testExecuteReturnsErrorWhenNoData(): void
    {
        $service = $this->createMock(AirQualityService::class);
        $service->expects(self::once())
            ->method('get')
            ->willReturn(null);

        $repository = $this->createMock(KeyValueRepository::class);

        $command = new AirQualityCommand($service, $repository);
        $tester = new CommandTester($command);
        $tester->execute([
            '--get' => true,
        ]);

        $output = $tester->getDisplay();
        self::assertStringContainsString('No air quality data available', $output);
        self::assertSame(CommandTester::FAILURE, $tester->getStatusCode());
    }

    public function testExecuteUpdatesDataAndReturnsResults(): void
    {
        $service = $this->createMock(AirQualityService::class);
        $service->expects(self::once())
            ->method('update')
            ->willReturn();

        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('getValue')
            ->willReturn([
                'score' => 7.5,
                'status' => 'Qualité moyenne',
                'aqi' => 65,
            ]);

        $command = new AirQualityCommand($service, $repository);
        $tester = new CommandTester($command);
        $tester->execute([]);

        $output = $tester->getDisplay();
        self::assertStringContainsString('Score:', $output);
        self::assertStringContainsString('7.5', $output);
        self::assertStringContainsString('Status:', $output);
        self::assertStringContainsString('Qualité moyenne', $output);
    }

    public function testExecuteShowsDetailedResults(): void
    {
        $service = $this->createMock(AirQualityService::class);
        $service->expects(self::once())
            ->method('get')
            ->willReturn([
                'score' => 9.0,
                'status' => 'Qualité excellente',
                'aqi' => 45,
                'aqi_level' => 'good',
                'pm25' => 20,
                'pm10' => 28,
                'ozone' => 35,
                'updated_at' => '2026-12-02T18:00:00+00:00',
            ]);

        $repository = $this->createMock(KeyValueRepository::class);

        $command = new AirQualityCommand($service, $repository);
        $tester = new CommandTester($command);
        $tester->execute(['--get' => true]);

        $output = $tester->getDisplay();
        self::assertStringContainsString('Qualité excellente', $output);
        self::assertStringContainsString('45', $output);
        self::assertStringContainsString('20 µg/m³', $output);
        self::assertStringContainsString('28 µg/m³', $output);
        self::assertStringContainsString('35 µg/m³', $output);
    }
}
