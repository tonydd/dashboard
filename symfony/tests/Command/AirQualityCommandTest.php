<?php

namespace App\Tests\Command;

use App\Command\AirQualityCommand;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\AirQualityService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AirQualityCommandTest extends TestCase
{
    private const PROVIDER_RESPONSE = '{"current":{"time":"2026-12-02T18:00","pm2_5":15,"pm10":20,"ozone":30,"nitrogen_dioxide":20,"sulphur_dioxide":5,"carbon_monoxide":2,"us_aqi":45},"hourly":{"time":["2026-12-02T18:00"]}}';

    public function testExecuteWithGetOption(): void
    {
        $command = new AirQualityCommand($this->createService($this->mockRepository([
            'score' => 8.5,
            'status' => 'Bonne qualité',
            'aqi' => 75,
            'updated_at' => '2026-12-02T18:00:00+00:00',
        ])));
        $tester = new CommandTester($command);
        $tester->execute(['--get' => true]);

        $output = $tester->getDisplay();
        self::assertStringContainsString('Score:', $output);
        self::assertStringContainsString('Bonne qualité', $output);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }

    public function testExecuteWithForceOption(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('setValue')
            ->with(KeyValueKey::AirQuality, self::callback(static fn (array $value): bool => $value['score'] >= 8 && $value['score'] <= 10));
        $repository->expects(self::once())
            ->method('getValue')
            ->willReturn(['score' => 9.9, 'status' => 'Qualité excellente']);

        $command = new AirQualityCommand($this->createService($repository));
        $tester = new CommandTester($command);
        $tester->execute(['--force' => true]);

        self::assertStringContainsString('updated successfully', $tester->getDisplay());
    }

    public function testExecuteWithoutOptionsUpdatesData(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('setValue')
            ->with(KeyValueKey::AirQuality, self::callback(static fn (array $value): bool => $value['score'] >= 8 && $value['score'] <= 10));
        $repository->expects(self::once())
            ->method('getValue')
            ->willReturn(['score' => 9.9, 'status' => 'Qualité excellente']);

        $command = new AirQualityCommand($this->createService($repository));
        $tester = new CommandTester($command);
        $tester->execute([]);

        self::assertStringContainsString('updated successfully', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }

    public function testExecuteReturnsErrorWhenNoData(): void
    {
        $command = new AirQualityCommand($this->createService($this->mockRepository(null)));
        $tester = new CommandTester($command);
        $tester->execute(['--get' => true]);

        self::assertStringContainsString('No air quality data available', $tester->getDisplay());
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    public function testExecuteUpdatesDataAndReturnsResults(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('setValue');
        $repository->expects(self::once())
            ->method('getValue')
            ->willReturn([
                'score' => 7.5,
                'status' => 'Qualité moyenne',
                'aqi' => 65,
            ]);

        $command = new AirQualityCommand($this->createService($repository));
        $tester = new CommandTester($command);
        $tester->execute([]);

        $output = $tester->getDisplay();
        self::assertStringContainsString('Score: 7.5', $output);
        self::assertStringContainsString('Qualité moyenne', $output);
        self::assertStringContainsString('AQI: 65', $output);
    }

    private function mockRepository(mixed $value): KeyValueRepository
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->willReturn($value);

        return $repository;
    }

    private function createService(KeyValueRepository $repository): AirQualityService
    {
        return new AirQualityService(
            new MockHttpClient([new MockResponse(self::PROVIDER_RESPONSE)]),
            $repository,
        );
    }
}
