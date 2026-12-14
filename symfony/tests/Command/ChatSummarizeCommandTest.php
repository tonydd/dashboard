<?php

namespace App\Tests\Command;

use App\Command\ChatSummarizeCommand;
use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Message\SummarizeChatMessage;
use App\Repository\ChatMessageRepository;
use Doctrine\ORM\EntityManagerInterface;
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

        $tester = new CommandTester(new ChatSummarizeCommand($repository, $bus, $this->createMock(EntityManagerInterface::class)));
        $exit = $tester->execute([]);

        self::assertSame(0, $exit);
        self::assertCount(1, $dispatched);
        self::assertSame(12, $dispatched[0]->chatMessageId);
    }

    public function testMessageIdOptionDispatchesSingleMessageAndResetsAttempts(): void
    {
        $message = $this->doneMessage(42);
        $message->setSummaryAttempts(ChatMessageRepository::MAX_SUMMARY_ATTEMPTS);

        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->expects(self::once())->method('find')->with(42)->willReturn($message);
        $repository->expects(self::never())->method('findUnsummarizedDone');

        // Le message est au plafond : le dispatch manuel est la façon de
        // réessayer, il doit donc réarmer le compteur.
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (SummarizeChatMessage $msg) use (&$dispatched): Envelope {
                $dispatched[] = $msg;

                return new Envelope($msg);
            });

        $tester = new CommandTester(new ChatSummarizeCommand($repository, $bus, $em));
        $exit = $tester->execute(['--message-id' => '42']);

        self::assertSame(0, $exit);
        self::assertSame(42, $dispatched[0]->chatMessageId);
        self::assertSame(0, $message->getSummaryAttempts(), 'Compteur de tentatives réarmé.');
    }

    public function testResetAttemptsOptionRearmsExhaustedMessagesBeforeDispatching(): void
    {
        $message = $this->doneMessage(7);
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->expects(self::once())
            ->method('resetExhaustedSummaryAttempts')
            ->willReturn(3);
        $repository->expects(self::once())
            ->method('findUnsummarizedDone')
            ->with(0, 50)
            ->willReturn([$message]);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturn(new Envelope(new SummarizeChatMessage(7)));

        $tester = new CommandTester(new ChatSummarizeCommand($repository, $bus, $this->createMock(EntityManagerInterface::class)));
        $exit = $tester->execute(['--reset-attempts' => true]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('3 message(s) abandonné(s) réarmé(s)', $tester->getDisplay());
    }

    public function testUnknownMessageIdFails(): void
    {
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('find')->willReturn(null);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $tester = new CommandTester(new ChatSummarizeCommand($repository, $bus, $this->createMock(EntityManagerInterface::class)));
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
