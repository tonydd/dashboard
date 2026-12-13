<?php

namespace App\Tests\Scheduler\Handler;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Repository\WaterHeaterStatRepository;
use App\Scheduler\Handler\ThermorScheduleHandler;
use App\Scheduler\Message\ThermorScheduleMessage;
use App\Service\ThermorApiRateLimiter;
use App\Service\ThermorScheduleService;
use App\Service\ThermorService;
use App\Service\ThermorStateParser;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * ThermorService and ThermorScheduleService are final readonly and therefore
 * not mockable: these tests wire the real services over a mocked
 * KeyValueRepository, so all behaviour is driven through stored key values.
 */
final class ThermorScheduleHandlerTest extends TestCase
{
    /**
     * Empty off-peak schedule: isOffPeakAt() is false whatever the wall clock
     * says, which keeps the first case deterministic.
     */
    private function emptySchedule(): array
    {
        return ['days' => array_fill_keys(
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
            [],
        )];
    }

    public function testDoesNothingWhenOffPeakStateUnchanged(): void
    {
        // Empty schedule => never off-peak, whatever the current wall clock is.
        $repository = $this->repositoryWithValues([
            KeyValueKey::ThermorSchedule->value => $this->emptySchedule(),
            KeyValueKey::ThermorScheduleState->value => ['isOffPeak' => false],
        ]);
        $repository->expects($this->never())->method('setValue');

        $this->handler($repository)(new ThermorScheduleMessage());
    }

    public function testDoesNothingWhileReconcileCooldownIsActive(): void
    {
        $repository = $this->repositoryWithValues([
            KeyValueKey::ThermorSchedule->value => $this->emptySchedule(),
            // Different from the never-off-peak schedule, so the state did change.
            KeyValueKey::ThermorScheduleState->value => ['isOffPeak' => true],
            KeyValueKey::ThermorScheduleRetry->value => [
                'retryAfter' => (new \DateTimeImmutable('+10 minutes'))->format(\DateTimeInterface::ATOM),
            ],
        ]);
        $repository->expects($this->never())->method('setValue');

        $this->handler($repository)(new ThermorScheduleMessage());
    }

    public function testRememberReconcileFailureWithoutRememberingStateWhenRateLimited(): void
    {
        $written = [];
        $repository = $this->repositoryWithValues([
            KeyValueKey::ThermorSchedule->value => $this->emptySchedule(),
            KeyValueKey::ThermorScheduleState->value => ['isOffPeak' => true],
            KeyValueKey::ThermorScheduleRetry->value => null,
            // Active backoff inside the real ThermorApiRateLimiter: acquire()
            // throws ThermorRateLimitedException before any HTTP call.
            KeyValueKey::ThermorApiRateLimit->value => [
                'tokens' => 0.0,
                'updatedAt' => (new \DateTimeImmutable('-5 minutes'))->format(\DateTimeInterface::ATOM),
                'backoffUntil' => (new \DateTimeImmutable('+5 minutes'))->format(\DateTimeInterface::ATOM),
                'backoffAttempts' => 1,
            ],
        ]);
        $repository->method('setValue')->willReturnCallback(
            static function (KeyValueKey $key, mixed $value) use (&$written): void {
                $written[$key->value] = $value;
            },
        );

        $this->handler($repository)(new ThermorScheduleMessage());

        self::assertArrayHasKey(KeyValueKey::ThermorScheduleRetry->value, $written);
        self::assertArrayNotHasKey(KeyValueKey::ThermorScheduleState->value, $written);

        $now = (new \DateTimeImmutable())->getTimestamp();
        $retryAfter = \DateTimeImmutable::createFromFormat(
            \DateTimeInterface::ATOM,
            $written[KeyValueKey::ThermorScheduleRetry->value]['retryAfter'],
        );
        self::assertNotFalse($retryAfter);
        self::assertGreaterThanOrEqual($now - 5 + 900, $retryAfter->getTimestamp());
        self::assertLessThanOrEqual($now + 5 + 900, $retryAfter->getTimestamp());
    }

    private function handler(KeyValueRepository $repository): ThermorScheduleHandler
    {
        $thermorService = new ThermorService(
            $this->createMock(EntityManagerInterface::class),
            new ArrayAdapter(),
            $repository,
            $this->createMock(SerializerInterface::class),
            $this->createMock(WaterHeaterStatRepository::class),
            new Filesystem(),
            $this->createMock(HttpClientInterface::class),
            new NullLogger(),
            new ThermorStateParser(),
            new ThermorApiRateLimiter($repository, new NullLogger()),
        );

        return new ThermorScheduleHandler(
            new ThermorScheduleService($repository),
            $thermorService,
        );
    }

    private function repositoryWithValues(array $values): KeyValueRepository & MockObject
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->method('getValue')->willReturnCallback(
            static fn (KeyValueKey $key): mixed => $values[$key->value] ?? null,
        );

        return $repository;
    }
}
