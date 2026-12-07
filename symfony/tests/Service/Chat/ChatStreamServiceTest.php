<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Service\Chat\ChatStreamService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ChatStreamServiceTest extends KernelTestCase
{
    public function testGenerateEmitsStagesTokensAndDoneThenPersists(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode(['results' => [
                    ['title' => 'Doc A', 'url' => 'https://a.example', 'content' => 'extrait A'],
                ]]));
            }
            if (str_contains($url, '/extract')) {
                return new MockResponse(json_encode(['extracts' => []]));
            }
            $body = json_decode((string) $options['body'], true);
            if (($body['stream'] ?? false) !== true) {
                return new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries":["q"]}']]]]));
            }

            return new MockResponse([
                "data: {\"choices\":[{\"delta\":{\"content\":\"Bonjour\"}}]}\n\n",
                "data: {\"choices\":[{\"delta\":{\"content\":\" le monde\"}}]}\n\ndata: [DONE]\n\n",
            ], ['response_headers' => ['Content-Type' => 'text/event-stream']]);
        });
        self::getContainer()->set(HttpClientInterface::class, $http);

        $user = $this->createUser($em, 'stream-ok-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream');
            $userMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::User)
                ->setContent('Salut')
                ->setStatus(ChatMessageStatus::Done);
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setStatus(ChatMessageStatus::Pending);
            $em->persist($conversation);
            $em->persist($userMessage);
            $em->persist($assistant);
            $em->flush();

            $service = self::getContainer()->get(ChatStreamService::class);
            $events = [];
            $emit = static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            };
            $service->generate($assistant, $emit);

            $names = array_column($events, 0);
            self::assertSame('created', $names[0]);
            self::assertSame($assistant->getId(), $events[0][1]['messageId']);
            $stages = array_values(array_map(
                static fn ($e) => $e[1]['stage'],
                array_filter($events, static fn ($e) => $e[0] === 'stage'),
            ));
            self::assertSame(['planning', 'search', 'reading', 'synthesis'], $stages);

            $tokens = array_values(array_filter($events, static fn ($e) => $e[0] === 'token'));
            self::assertCount(2, $tokens);
            self::assertSame('Bonjour', $tokens[0][1]['text']);
            self::assertSame(' le monde', $tokens[1][1]['text']);
            foreach ($tokens as $token) {
                self::assertGreaterThanOrEqual(35, $token[1]['progress']);
                // Trop peu de tokens pour un débit fiable : ETA masquée.
                self::assertNull($token[1]['eta_seconds']);
                self::assertArrayHasKey('tokens_estimated', $token[1]);
            }

            $done = end($events);
            self::assertSame('done', $done[0]);
            self::assertSame('Bonjour le monde', $done[1]['content']);
            self::assertEquals([['id' => 1, 'title' => 'Doc A', 'url' => 'https://a.example']], $done[1]['sources']);

            $em->clear();
            $stored = $em->find(ChatMessage::class, $assistant->getId());
            self::assertSame(ChatMessageStatus::Done, $stored->getStatus());
            self::assertSame('Bonjour le monde', $stored->getContent());
            self::assertEquals([['id' => 1, 'title' => 'Doc A', 'url' => 'https://a.example']], $stored->getSources());
            self::assertNotNull($stored->getStartedAt());
            self::assertNotNull($stored->getFinishedAt());
        } finally {
            $this->removeUser($em, $user);
        }
    }

    public function testGenerateWaitsWhenMiddlewareIsUnavailable(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode(['results' => []]));
            }

            return new MockResponse('{"detail":"indisponible"}', ['http_code' => 503]);
        });
        self::getContainer()->set(HttpClientInterface::class, $http);

        $user = $this->createUser($em, 'stream-wait-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream wait');
            $userMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::User)
                ->setContent('Salut')
                ->setStatus(ChatMessageStatus::Done);
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setMode('local')
                ->setStatus(ChatMessageStatus::Pending);
            $em->persist($conversation);
            $em->persist($userMessage);
            $em->persist($assistant);
            $em->flush();

            $service = self::getContainer()->get(ChatStreamService::class);
            $events = [];
            $emit = static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            };
            $status = $service->generate($assistant, $emit, true);

            self::assertSame(ChatMessageStatus::Waiting, $status);
            $last = end($events);
            self::assertSame('waiting', $last[0]);
            self::assertSame(ChatStreamService::WAITING_MESSAGE, $last[1]['message']);
            self::assertSame($assistant->getId(), $last[1]['messageId']);

            $em->clear();
            $stored = $em->find(ChatMessage::class, $assistant->getId());
            self::assertSame(ChatMessageStatus::Waiting, $stored->getStatus());
            self::assertSame(ChatStreamService::WAITING_MESSAGE, $stored->getError());
            // Pas de fin : la génération sera relancée automatiquement.
            self::assertNull($stored->getFinishedAt());
        } finally {
            $this->removeUser($em, $user);
        }
    }

    public function testGenerateFailsDefinitivelyWhenRetryBudgetIsExhausted(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            return new MockResponse('{"detail":"indisponible"}', ['http_code' => 503]);
        });
        self::getContainer()->set(HttpClientInterface::class, $http);

        $user = $this->createUser($em, 'stream-budget-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream budget');
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setMode('local')
                ->setStatus(ChatMessageStatus::Pending);
            $em->persist($conversation);
            $em->persist($assistant);
            $em->flush();

            $service = self::getContainer()->get(ChatStreamService::class);
            $events = [];
            $emit = static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            };
            $status = $service->generate($assistant, $emit, false);

            self::assertSame(ChatMessageStatus::Error, $status);
            $last = end($events);
            self::assertSame('error', $last[0]);
            self::assertStringContainsString('plusieurs tentatives', $last[1]['message']);

            $em->clear();
            $stored = $em->find(ChatMessage::class, $assistant->getId());
            self::assertSame(ChatMessageStatus::Error, $stored->getStatus());
            self::assertNotNull($stored->getFinishedAt());
        } finally {
            $this->removeUser($em, $user);
        }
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
