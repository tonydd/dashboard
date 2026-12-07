<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Service\Chat\ChatStreamRelay;
use App\Service\Chat\InMemoryChatEventBus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ChatStreamRelayTest extends KernelTestCase
{
    public function testRelayEmitsEventsInOrderUntilTerminalEvent(): void
    {
        $bus = new InMemoryChatEventBus();
        $bus->publish(1, 'created', ['messageId' => 1]);
        $bus->publish(1, 'token', ['text' => 'Bonjour']);
        $bus->publish(1, 'done', ['messageId' => 1, 'content' => 'Bonjour']);

        $em = $this->createMock(EntityManagerInterface::class);
        $relay = new ChatStreamRelay($bus, $em, 0, 1, 0);

        $events = [];
        $relay->relay(1, static function (string $event, array $payload) use (&$events): void {
            $events[] = [$event, $payload];
        }, static function (): void {});

        self::assertSame([['created', ['messageId' => 1]], ['token', ['text' => 'Bonjour']], ['done', ['messageId' => 1, 'content' => 'Bonjour']]], $events);
    }

    public function testRelayFallsBackToDatabaseTerminalStateWhenEventsAreGone(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $bus = new InMemoryChatEventBus(); // Aucun événement : TTL expiré ou worker mort.

        $user = $this->createUser($em, 'relay-done-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Relay');
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('Réponse complète.')
                ->setStatus(ChatMessageStatus::Done);
            $assistant->setSources([['id' => 1, 'title' => 'Doc', 'url' => 'https://a.example']]);
            $em->persist($conversation);
            $em->persist($assistant);
            $em->flush();

            $relay = new ChatStreamRelay($bus, $em, 0, 1, 0);
            $events = [];
            $relay->relay((int) $assistant->getId(), static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            }, static function (): void {});

            self::assertCount(1, $events);
            self::assertSame('done', $events[0][0]);
            self::assertSame('Réponse complète.', $events[0][1]['content']);
            // Les sources proviennent du JSON en base : ordre des clés non garanti.
            self::assertEquals([['id' => 1, 'title' => 'Doc', 'url' => 'https://a.example']], $events[0][1]['sources']);
        } finally {
            $this->removeUser($em, $user);
        }
    }

    public function testRelayStopsWhenMessageIsDeleted(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $relay = new ChatStreamRelay(new InMemoryChatEventBus(), $em, 0, 1, 0);

        $events = [];
        $relay->relay(999999999, static function (string $event, array $payload) use (&$events): void {
            $events[] = [$event, $payload];
        }, static function (): void {});

        self::assertSame([], $events);
    }

    private function createUser(EntityManagerInterface $em, string $prefix): DashboardUser
    {
        $user = (new DashboardUser($prefix.bin2hex(random_bytes(6))))->setPassword('unused');
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function removeUser(EntityManagerInterface $em, DashboardUser $user): void
    {
        $em->clear();
        $stored = $em->getRepository(DashboardUser::class)->find($user->getId());
        if ($stored !== null) {
            $em->remove($stored);
            $em->flush();
        }
    }
}
