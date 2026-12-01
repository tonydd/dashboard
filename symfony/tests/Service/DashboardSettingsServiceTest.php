<?php

namespace App\Tests\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\DashboardSettingsService;
use PHPUnit\Framework\TestCase;

final class DashboardSettingsServiceTest extends TestCase
{
    public function testMissingOrInvalidStoredValueUsesSafeDefault(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::exactly(2))
            ->method('getValue')
            ->with(KeyValueKey::DashboardSlideshowReturnSeconds)
            ->willReturnOnConsecutiveCalls(null, 'not-an-integer');

        $settings = new DashboardSettingsService($repository);

        self::assertSame(900, $settings->slideshowReturnSeconds());
        self::assertSame(900, $settings->slideshowReturnSeconds());
    }

    public function testMissingSlideshowDurationUsesTwentyMinutes(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->willReturn(null);

        $settings = new DashboardSettingsService($repository);

        self::assertSame(1200, $settings->slideshowDurationSeconds());
    }

    public function testReadsAndPersistsValidatedDuration(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('getValue')
            ->with(KeyValueKey::DashboardSlideshowReturnSeconds)
            ->willReturn(1200);
        $repository->expects(self::once())
            ->method('setValue')
            ->with(KeyValueKey::DashboardSlideshowReturnSeconds, 1200);

        $settings = new DashboardSettingsService($repository);
        self::assertSame(1200, $settings->slideshowReturnSeconds());
        $settings->setSlideshowReturnSeconds(1200);
    }

    public function testReadsAndPersistsValidatedSlideshowDuration(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('getValue')
            ->with(KeyValueKey::DashboardSlideshowDurationSeconds)
            ->willReturn(1800);
        $repository->expects(self::once())
            ->method('setValue')
            ->with(KeyValueKey::DashboardSlideshowDurationSeconds, 1800);

        $settings = new DashboardSettingsService($repository);
        self::assertSame(1800, $settings->slideshowDurationSeconds());
        $settings->setSlideshowDurationSeconds(1800);
    }

    public function testRejectsValuesOutsideTheAllowedRangeAndNonIntegers(): void
    {
        foreach ([59, 86401, 900.0, '900', null] as $value) {
            self::assertNull(DashboardSettingsService::validateSlideshowSeconds($value));
        }

        self::assertSame(60, DashboardSettingsService::validateSlideshowSeconds(60));
        self::assertSame(86400, DashboardSettingsService::validateSlideshowSeconds(86400));
    }
}
