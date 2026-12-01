<?php

namespace App\Tests\Service;

use App\Service\ReminderSchedule;
use PHPUnit\Framework\TestCase;

final class ReminderScheduleTest extends TestCase
{
    public function testDaylightSavingAndShortMonths(): void
    {
        $schedule = new ReminderSchedule('Europe/Paris');
        $utc = new \DateTimeZone('UTC');
        $next = static fn (string $cron, string $after): ?string => $schedule->next($cron, new \DateTimeImmutable($after, $utc))?->format('Y-m-d H:i');

        self::assertSame('2026-03-30 00:30', $next('30 2 * * *', '2026-03-28 02:00'));
        self::assertSame('2026-10-25 00:30', $next('30 2 * * *', '2026-10-24 02:00'));
        self::assertSame('2026-10-26 01:30', $next('30 2 * * *', '2026-10-25 00:30'));
        self::assertSame('2026-10-25 02:00', $next('* * * * *', '2026-10-25 00:59'));
        self::assertSame('2026-10-25 02:30', $next('30 2,3 * * *', '2026-10-25 01:15'));
        self::assertSame('2026-03-31 07:00', $next('0 9 31 * *', '2026-01-31 08:00'));
    }

    public function testEndIsInclusiveAndInvalidExpressionsAreRejected(): void
    {
        $schedule = new ReminderSchedule('Europe/Paris');
        $after = new \DateTimeImmutable('2026-01-01 08:00 UTC');
        self::assertNotNull($schedule->next('0 10 * * *', $after, new \DateTimeImmutable('2026-01-01 09:00 UTC')));
        self::assertNull($schedule->next('0 10 * * *', $after, new \DateTimeImmutable('2026-01-01 08:59 UTC')));
        $this->expectException(\InvalidArgumentException::class);
        $schedule->next('@daily', $after);
    }

    public function testLocalInputUsesFirstFoldAndRejectsGap(): void
    {
        $schedule = new ReminderSchedule('Europe/Paris');
        self::assertSame('2026-10-25 00:30', $schedule->localDate('2026-10-25T02:30')->format('Y-m-d H:i'));
        $this->expectException(\InvalidArgumentException::class);
        $schedule->localDate('2026-03-29T02:30');
    }

    public function testPreviousDuringRepeatedHourUsesFirstOccurrence(): void
    {
        $schedule = new ReminderSchedule('Europe/Paris');
        $at = new \DateTimeImmutable('2026-10-25 01:15 UTC');
        $cutoff = $at->modify('-24 hours');
        self::assertSame('2026-10-25 00:59', $schedule->previous('* * * * *', $at, $cutoff)?->format('Y-m-d H:i'));
        self::assertSame('2026-10-25 00:30', $schedule->previous('30 2 * * *', $at, $cutoff)?->format('Y-m-d H:i'));
        self::assertNull($schedule->previous('0 0 * * *', $at, $at->modify('-10 minutes')));
    }
}
