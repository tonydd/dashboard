<?php

namespace App\Tests\Scheduler\Handler;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Message\SummarizeChatMessage;
use App\Repository\ChatMessageRepository;
use App\Scheduler\Handler\ChatMemorySweepHandler;
use App\Scheduler\Message\ChatMemorySweepMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class ChatMemorySweepHandlerTest extends TestCase
{
    public function testSweepWaitsOneMinuteAfterConversationCreationBeforeDispatchingSummaries(): void
    {
        $message = (new ChatMessage())
            ->setConversation(new ChatConversation())
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent('réponse');
        $ref = new \ReflectionProperty(ChatMessage::class, 'id');
        $ref->setValue($message, 21);

        $repository = $this->createMock(ChatMessageRepository::class);
        // Le sweep ne retient que les messages des conversations créées depuis plus d'1 min.
        $repository->expects(self::once())
            ->method('findUnsummarizedDone')
            ->with(1, 20)
            ->willReturn([$message]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (SummarizeChatMessage $msg) use (&$dispatched): Envelope {
                $dispatched[] = $msg;

                return new Envelope($msg);
            });

        (new ChatMemorySweepHandler($repository, $bus))(new ChatMemorySweepMessage());

        self::assertCount(1, $dispatched);
        self::assertSame(21, $dispatched[0]->chatMessageId);
    }
}
