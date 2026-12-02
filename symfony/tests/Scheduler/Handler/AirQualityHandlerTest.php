<?php

namespace App\Tests\Scheduler\Handler;

use App\Scheduler\Handler\AirQualityHandler;
use App\Scheduler\Message\AirQualityMessage;
use App\Service\AirQualityService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Stamp\TransportMessageStamp;

final class AirQualityHandlerTest extends TestCase
{
    public function testInvokesServiceUpdate(): void
    {
        $service = $this->createMock(AirQualityService::class);
        $service->expects(self::once())
            ->method('update')
            ->willReturn();

        $handler = new AirQualityHandler($service);
        $message = new AirQualityMessage();

        $handler($message);

        self::assertTrue(true);
    }

    public function testMessageIsDispatched(): void
    {
        $service = $this->createMock(AirQualityService::class);
        $service->expects(self::once())
            ->method('update');

        $handler = new AirQualityHandler($service);

        $this->expectException(TransportMessageStamp::class);
        $handler(new AirQualityMessage());
    }
}
