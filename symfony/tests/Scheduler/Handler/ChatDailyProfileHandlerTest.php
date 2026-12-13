<?php

namespace App\Tests\Scheduler\Handler;

use App\Message\ConsolidateDailyProfilesMessage;
use App\Scheduler\Handler\ChatDailyProfileHandler;
use App\Scheduler\Message\ChatDailyProfileMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class ChatDailyProfileHandlerTest extends TestCase
{
    public function testDispatchesTheConsolidationOnTheAsyncBus(): void
    {
        $dispatched = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (ConsolidateDailyProfilesMessage $message) use (&$dispatched): Envelope {
                $dispatched = $message;

                return new Envelope($message);
            });

        (new ChatDailyProfileHandler($bus))(new ChatDailyProfileMessage());

        self::assertInstanceOf(ConsolidateDailyProfilesMessage::class, $dispatched, 'Le travail réel part sur le transport async, pas dans le worker du scheduler.');
    }
}
