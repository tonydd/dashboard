<?php

namespace App\Tests\Service\Chat;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatProUsageService;
use PHPUnit\Framework\TestCase;

final class ChatProUsageServiceTest extends TestCase
{
    public function testGetReturnsZerosWhenNothingStored(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->with(KeyValueKey::ChatProUsage)->willReturn(null);
        $repository->method('getUpdatedAt')->with(KeyValueKey::ChatProUsage)->willReturn(null);

        $service = new ChatProUsageService($repository);
        self::assertSame(
            ['requests' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'updatedAt' => null],
            $service->get(),
        );
    }

    public function testRecordIncrementsCumulatively(): void
    {
        $stored = null;
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->willReturnCallback(static function () use (&$stored) {
            return $stored;
        });
        $repository->method('getUpdatedAt')->willReturn(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $repository->method('setValue')->willReturnCallback(static function (KeyValueKey $key, mixed $value) use (&$stored): void {
            self::assertSame(KeyValueKey::ChatProUsage, $key);
            $stored = $value;
        });

        $service = new ChatProUsageService($repository);
        $state = $service->record(100, 40);
        self::assertSame(1, $state['requests']);
        self::assertSame(100, $state['inputTokens']);
        self::assertSame(40, $state['outputTokens']);
        self::assertSame('2026-12-05T10:00:00+00:00', $state['updatedAt']);

        $state = $service->record(200, 60);
        self::assertSame(2, $state['requests']);
        self::assertSame(300, $state['inputTokens']);
        self::assertSame(100, $state['outputTokens']);
    }
}
