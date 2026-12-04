<?php

namespace App\Tests\Scheduler\Handler;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;
use App\Scheduler\Handler\AirQualityHandler;
use App\Scheduler\Message\AirQualityMessage;
use App\Service\AirQualityService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AirQualityHandlerTest extends TestCase
{
    public function testInvokesServiceUpdate(): void
    {
        $repository = $this->createMock(KeyValueRepository::class);
        $repository->expects(self::once())
            ->method('setValue')
            ->with(KeyValueKey::AirQuality, self::isArray());

        $service = new AirQualityService(
            new MockHttpClient([new MockResponse('{"current":{"time":"2026-12-02T18:00"},"hourly":{"time":["2026-12-02T18:00"]}}')]),
            $repository,
        );

        $handler = new AirQualityHandler($service);
        $handler(new AirQualityMessage());
    }
}
