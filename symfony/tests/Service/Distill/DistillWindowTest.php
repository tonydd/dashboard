<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\DistillSettings;
use App\Service\Distill\DistillWindow;
use PHPUnit\Framework\TestCase;

final class DistillWindowTest extends TestCase
{
    public function testDeadlineStaysSameDayWhenRunStartsBeforeIt(): void
    {
        $window = new DistillWindow('Europe/Paris', '04:00');
        $now = new \DateTimeImmutable('2026-12-10 02:00:00', new \DateTimeZone('Europe/Paris'));

        self::assertSame('2026-12-10 04:00:00', $window->deadline(null, $now)->format('Y-m-d H:i:s'));
    }

    public function testDeadlineMovesToNextDayWhenTheHourAlreadyPassed(): void
    {
        $window = new DistillWindow('Europe/Paris', '04:00');
        $now = new \DateTimeImmutable('2026-12-10 05:30:00', new \DateTimeZone('Europe/Paris'));

        self::assertSame('2026-12-11 04:00:00', $window->deadline(null, $now)->format('Y-m-d H:i:s'));
    }

    public function testExplicitUntilOverridesTheDefaultDeadline(): void
    {
        $window = new DistillWindow('Europe/Paris', '04:00');
        $now = new \DateTimeImmutable('2026-12-10 02:00:00', new \DateTimeZone('Europe/Paris'));

        self::assertSame('2026-12-10 03:30:00', $window->deadline('03:30', $now)->format('Y-m-d H:i:s'));
    }

    public function testInvalidDeadlineIsRejected(): void
    {
        $window = new DistillWindow('Europe/Paris', '04:00');

        $this->expectException(\InvalidArgumentException::class);
        $window->deadline('4h', new \DateTimeImmutable('now'));
    }

    public function testLocalDayBoundsAreConvertedToUtc(): void
    {
        $window = new DistillWindow('Europe/Paris', '04:00');

        [$from, $to] = $window->localDayBoundsUtc('2026-12-09');

        // Paris est en UTC+1 en décembre : la journée locale commence à 23:00 UTC la veille.
        self::assertSame('2026-12-08 23:00:00', $from->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-09 23:00:00', $to->format('Y-m-d H:i:s'));
        self::assertSame($from->modify('+1 day')->format('c'), $to->format('c'));
        self::assertSame('UTC', $from->getTimezone()->getName());
    }

    public function testSummerTimeOffsetsAreHonoured(): void
    {
        $window = new DistillWindow('Europe/Paris', '04:00');

        [$from] = $window->localDayBoundsUtc('2026-07-01');

        self::assertSame('2026-06-30 22:00:00', $from->format('Y-m-d H:i:s'));
    }

    public function testSettingsExposeSafeDefaults(): void
    {
        $settings = new DistillSettings([]);

        self::assertFalse($settings->enabled());
        self::assertSame('Europe/Paris', $settings->timezone());
        self::assertSame('04:00', $settings->deadline());
        self::assertSame('standard', $settings->replayLevel());
        self::assertSame(5000, $settings->requestIntervalMs());
    }

    public function testEnabledAcceptsStringBooleansFromTheEnvironment(): void
    {
        self::assertTrue((new DistillSettings(['enabled' => 'true']))->enabled());
        self::assertFalse((new DistillSettings(['enabled' => 'false']))->enabled());
        self::assertFalse((new DistillSettings(['enabled' => '0']))->enabled());
    }

    public function testOpenRouterConfigurationRequiresKeyModelAndFreeVariant(): void
    {
        self::assertSame(
            ['openrouter_api_key_missing', 'openrouter_model_missing'],
            (new DistillSettings([]))->openRouterConfigurationErrors(),
        );
        self::assertSame(
            ['openrouter_model_not_free_variant'],
            (new DistillSettings(['openrouter_api_key' => 'x', 'openrouter_model' => 'vendor/model']))->openRouterConfigurationErrors(),
        );
        self::assertSame(
            [],
            (new DistillSettings(['openrouter_api_key' => 'x', 'openrouter_model' => 'vendor/model:free']))->openRouterConfigurationErrors(),
        );
    }
}
