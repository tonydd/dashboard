<?php

namespace App\Tests\Service;

use App\Service\NotificationRuleEvaluator;
use PHPUnit\Framework\TestCase;

final class NotificationRuleEvaluatorTest extends TestCase
{
    public function testCrossingUnavailableRearmingAndRepeat(): void
    {
        $evaluator = new NotificationRuleEvaluator();
        $now = new \DateTimeImmutable('2026-01-01 12:00:00 UTC');
        $evaluate = static fn ($value, $previous, $last, $interval, $time) => $evaluator->evaluate(
            $value, 'lt', 0, null, $previous, null, $last, $interval, $time,
        );

        self::assertSame(['match' => true, 'subject' => null, 'notify' => true], $evaluate(-1, null, null, 3600, $now));
        self::assertSame(['match' => true, 'subject' => null, 'notify' => false], $evaluate(null, true, $now, 3600, $now));
        self::assertFalse($evaluate(-1, true, $now, 3600, $now->modify('+3599 seconds'))['notify']);
        self::assertTrue($evaluate(-1, true, $now, 3600, $now->modify('+3600 seconds'))['notify']);
        self::assertFalse($evaluate(-1, true, $now, null, $now->modify('+1 day'))['notify']);
        self::assertSame(['match' => false, 'subject' => null, 'notify' => false], $evaluate(0, true, $now, 3600, $now));
        self::assertTrue($evaluate(-1, false, $now, 3600, $now)['notify']);
    }

    public function testNewTrainIsAnIndependentEvent(): void
    {
        $evaluator = new NotificationRuleEvaluator();
        $now = new \DateTimeImmutable('2026-01-01 12:00:00 UTC');
        self::assertFalse($evaluator->evaluate(true, 'eq', true, 'train-a', true, 'train-a', $now, null, $now)['notify']);
        self::assertTrue($evaluator->evaluate(true, 'eq', true, 'train-b', true, 'train-a', $now, null, $now)['notify']);
        self::assertSame(
            ['match' => true, 'subject' => 'train-a', 'notify' => false],
            $evaluator->evaluate(null, 'eq', true, null, true, 'train-a', $now, null, $now),
        );
    }

    public function testInvalidConditionsAreRejected(): void
    {
        $evaluator = new NotificationRuleEvaluator();
        $now = new \DateTimeImmutable('2026-01-01 UTC');
        foreach ([
            [true, 'lt', true, null],
            [true, 'eq', 1, null],
            [1, 'gt', INF, null],
            [1, 'unknown', 0, null],
            [1, 'eq', 1, 0],
        ] as [$value, $operator, $threshold, $interval]) {
            try {
                $evaluator->evaluate($value, $operator, $threshold, null, null, null, null, $interval, $now);
                self::fail('Invalid condition must be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
