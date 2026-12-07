<?php

namespace App\Tests\Scheduler\Handler;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Repository\ChatMessageRepository;
use App\Scheduler\Handler\ChatStaleGenerationSweepHandler;
use App\Scheduler\Message\ChatStaleGenerationSweepMessage;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class ChatStaleGenerationSweepHandlerTest extends TestCase
{
    public function testSweepClosesStaleGenerationsToFreeTheUserLock(): void
    {
        $running = (new ChatMessage())
            ->setConversation(new ChatConversation())
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Running)
            ->setContent('');
        $waiting = (new ChatMessage())
            ->setConversation(new ChatConversation())
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Waiting)
            ->setContent('');

        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->expects(self::once())
            ->method('findStaleInProgress')
            ->with(30)
            ->willReturn([$running, $waiting]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        (new ChatStaleGenerationSweepHandler($em, $repository))(new ChatStaleGenerationSweepMessage());

        foreach ([$running, $waiting] as $chatMessage) {
            self::assertSame(ChatMessageStatus::Error, $chatMessage->getStatus(), 'Le verrou est libéré.');
            self::assertStringContainsString('Relancez la réponse', (string) $chatMessage->getError());
            self::assertNotNull($chatMessage->getFinishedAt());
        }
    }

    public function testSweepLeavesRunningGenerationAloneWhenNothingIsStale(): void
    {
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->expects(self::once())
            ->method('findStaleInProgress')
            ->with(30)
            ->willReturn([]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        (new ChatStaleGenerationSweepHandler($em, $repository))(new ChatStaleGenerationSweepMessage());
    }
}
