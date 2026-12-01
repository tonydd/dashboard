<?php

namespace App\Tests\Service;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\WasteCollectionService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class WasteCollectionServiceTest extends TestCase
{
    public function testSelectsNextValidDateForEachBinIncludingTodayAndNextYear(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->with(KeyValueKey::WasteCollections)->willReturn([
            'household' => ['2027-01-13', '2026-12-30', '2026-12-16'],
            'recycling' => ['2027-01-08', '2026-12-24'],
        ]);
        $service = new WasteCollectionService($repository, $this->createMock(LoggerInterface::class));

        self::assertSame(['household' => '2026-12-30', 'recycling' => '2027-01-08'],
            $service->nextCollections(new \DateTimeImmutable('2026-12-30T00:30:00+01:00')));
        self::assertSame(['household' => null, 'recycling' => null],
            $service->nextCollections(new \DateTimeImmutable('2028-01-01T12:00:00+01:00')));
    }

    public function testInvalidCalendarIsReportedInsteadOfSuggestingAnIncorrectDate(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->willReturn([
            'household' => ['2026-12-02', '2026-12-32'],
            'recycling' => ['2026-12-11'],
        ]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Invalid stored waste collection date.', ['type' => 'household']);
        $service = new WasteCollectionService($repository, $logger);

        self::assertSame(['household' => null, 'recycling' => '2026-12-11'],
            $service->nextCollections(new \DateTimeImmutable('2026-12-01T12:00:00+01:00')));
    }
}
