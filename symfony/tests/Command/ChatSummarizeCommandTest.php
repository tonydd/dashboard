<?php

namespace App\Tests\Command;

use App\Command\ChatSummarizeCommand;
use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Message\SummarizeChatMessage;
use App\Repository\ChatMessageRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class ChatSummarizeCommandTest extends TestCase
{
    public function testWithoutOptionDispatchesAllUnsummarizedDoneRegardlessOfAge(): void
    {
        $message = $this->doneMessage(12);
        $repository = $this->createMock(ChatMessageRepository::class);
        // findUnsummarizedDone(0, ...) : aucune limite d'âge, c'est le forçage immédiat.
        $repository->expects(self::once())
            ->method('findUnsummarizedDone')
            ->with(0, 50)
            ->willReturn([$message]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (SummarizeChatMessage $msg) use (&$dispatched): Envelope {
                $dispatched[] = $msg;

                return new Envelope($msg);
            });

        $tester = new CommandTester(new ChatSummarizeCommand($repository, $bus));
        $exit = $tester->execute([]);

        self::assertSame(0, $exit);
        self::assertCount(1, $dispatched);
        self::assertSame(12, $dispatched[0]->chatMessageId);
    }

    public function testMessageIdOptionDispatchesSingleMessage(): void
    {
        $message = $this->doneMessage(42);
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->expects(self::once())->method('find')->with(42)->willReturn($message);
        $repository->expects(self::never())->method('findUnsummarizedDone');

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (SummarizeChatMessage $msg) use (&$dispatched): Envelope {
                $dispatched[] = $msg;

                return new Envelope($msg);
            });

        $tester = new CommandTester(new ChatSummarizeCommand($repository, $bus));
        $exit = $tester->execute(['--message-id' => '42']);

        self::assertSame(0, $exit);
        self::assertSame(42, $dispatched[0]->chatMessageId);
    }

    public function testUnknownMessageIdFails(): void
    {
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('find')->willReturn(null);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $tester = new CommandTester(new ChatSummarizeCommand($repository, $bus));
        $exit = $tester->execute(['--message-id' => '999']);

        self::assertSame(2, $exit, 'Command::INVALID.');
    }

    private function doneMessage(int $id): ChatMessage
    {
        $message = (new ChatMessage())
            ->setConversation(new ChatConversation())
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent('réponse');
        $ref = new \ReflectionProperty(ChatMessage::class, 'id');
        $ref->setValue($message, $id);

        return $message;
    }
}
