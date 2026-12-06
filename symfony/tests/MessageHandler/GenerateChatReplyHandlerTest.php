<?php

namespace App\Tests\MessageHandler;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Message\GenerateChatReply;
use App\MessageHandler\GenerateChatReplyHandler;
use App\Enum\KeyValueKey;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatContextBuilder;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\ChatProUsageService;
use App\Service\Chat\ChatResearchService;
use App\Service\Chat\ChatStreamService;
use App\Service\Chat\MistralApiClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GenerateChatReplyHandlerTest extends TestCase
{
    public function testPendingMessageBecomesDoneWithReply(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('gen-user'))->setTitle('Test');
        $userMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Bonjour')->setStatus(ChatMessageStatus::Done);
        $assistantMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setStatus(ChatMessageStatus::Pending);

        // Mode local = pipeline recherche : planification, recherche prioritaire,
        // recherche générale (dédup), extraction plein texte, synthèse streamée.
        $handler = $this->buildHandler($assistantMessage, [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["Bonjour"]}']]]])),
            new MockResponse(json_encode(['results' => [['title' => 'Wikipedia', 'url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'content' => '…']]])),
            new MockResponse(json_encode(['results' => [['title' => 'Wikipedia', 'url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'content' => '…']]])),
            new MockResponse(json_encode(['extracts' => [['url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'ok' => true, 'text' => 'Texte complet de la page.']]])),
            new MockResponse([
                "data: {\"choices\":[{\"delta\":{\"content\":\"Salut !\"}}]}\n\n",
                "data: [DONE]\n\n",
            ], ['response_headers' => ['Content-Type' => 'text/event-stream']]),
        ]);
        $handler(new GenerateChatReply(42));

        self::assertSame(ChatMessageStatus::Done, $assistantMessage->getStatus());
        self::assertSame('Salut !', $assistantMessage->getContent());
        self::assertCount(1, $assistantMessage->getSources() ?? [], 'Source dédupliquée par URL.');
        self::assertNotNull($assistantMessage->getStartedAt());
        self::assertNotNull($assistantMessage->getFinishedAt());
        self::assertNull($assistantMessage->getError());
    }

    public function testMiddlewareErrorBecomesMessageErrorWithoutThrowing(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('gen-user'));
        $assistantMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setStatus(ChatMessageStatus::Pending);

        $handler = $this->buildHandler($assistantMessage, [
            new MockResponse('unavailable', ['http_code' => 503]),
        ]);
        $handler(new GenerateChatReply(42));

        self::assertSame(ChatMessageStatus::Error, $assistantMessage->getStatus());
        self::assertNotNull($assistantMessage->getError());
        self::assertNotNull($assistantMessage->getFinishedAt());
    }

    public function testAlreadyDoneMessageIsIgnored(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('gen-user'));
        $assistantMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('Déjà répondu')->setStatus(ChatMessageStatus::Done);

        $calls = 0;
        $handler = $this->buildHandler($assistantMessage, [], $calls);
        $handler(new GenerateChatReply(42));

        self::assertSame(0, $calls, 'Aucun appel HTTP ne doit avoir lieu.');
        self::assertSame(ChatMessageStatus::Done, $assistantMessage->getStatus());
        self::assertNull($assistantMessage->getStartedAt());
    }

    public function testProModeRoutesToMistralAndRecordsUsage(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('gen-pro'))->setTitle('Test pro');
        $assistantMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setMode('pro')->setStatus(ChatMessageStatus::Pending);

        $storedUsage = null;
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->with(KeyValueKey::ChatProUsage)->willReturnCallback(static fn () => $storedUsage);
        $keyValues->method('getUpdatedAt')->willReturn(null);
        $keyValues->method('setValue')->willReturnCallback(static function (KeyValueKey $key, mixed $value) use (&$storedUsage): void {
            $storedUsage = $value;
        });

        $mistralCalls = 0;
        $handler = $this->buildHandler(
            $assistantMessage,
            [],
            $middlewareCalls,
            [
                new MockResponse([
                    "data: {\"choices\":[{\"delta\":{\"content\":\"Réponse experte.\"}}]}\n\n",
                    "data: {\"choices\":[{\"delta\":{}}],\"usage\":{\"prompt_tokens\":321,\"completion_tokens\":87}}\n\n",
                    "data: [DONE]\n\n",
                ], ['response_headers' => ['Content-Type' => 'text/event-stream']]),
            ],
            $mistralCalls,
            new ChatProUsageService($keyValues),
        );
        $handler(new GenerateChatReply(42));

        self::assertSame(1, $mistralCalls, 'Le mode pro doit appeler Mistral.');
        self::assertSame(0, $middlewareCalls, 'Le mode pro ne doit pas toucher au middleware local (ni à son verrou).');
        self::assertSame(ChatMessageStatus::Done, $assistantMessage->getStatus());
        self::assertSame('Réponse experte.', $assistantMessage->getContent());
        self::assertSame(['requests' => 1, 'inputTokens' => 321, 'outputTokens' => 87], $storedUsage);
    }

    public function testProModeMistralErrorBecomesMessageErrorWithoutUsageRecord(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('gen-pro-err'));
        $assistantMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setMode('pro')->setStatus(ChatMessageStatus::Pending);

        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn(null);
        $keyValues->method('getUpdatedAt')->willReturn(null);
        $keyValues->expects(self::never())->method('setValue');

        $handler = $this->buildHandler(
            $assistantMessage,
            [],
            $middlewareCalls,
            [new MockResponse('{"error":"rate_limited"}', ['http_code' => 429])],
            $mistralCalls,
            new ChatProUsageService($keyValues),
        );
        $handler(new GenerateChatReply(42));

        self::assertSame(ChatMessageStatus::Error, $assistantMessage->getStatus());
        self::assertStringContainsString('rate-limit', (string) $assistantMessage->getError());
    }

    /**
     * @param MockResponse[] $middlewareResponses Réponses du middleware local
     * @param MockResponse[] $mistralResponses Réponses de l'API Mistral
     */
    private function buildHandler(
        ChatMessage $assistantMessage,
        array $middlewareResponses,
        ?int &$middlewareCalls = null,
        array $mistralResponses = [],
        ?int &$mistralCalls = null,
        ?ChatProUsageService $proUsage = null,
    ): GenerateChatReplyHandler {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($assistantMessage);
        $em->method('flush');

        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn([
            (new ChatMessage())->setConversation($assistantMessage->getConversation())->setRole(ChatMessageRole::User)->setContent('Bonjour'),
        ]);

        $middlewareCalls = 0;
        $middlewareHttp = new MockHttpClient(static function () use (&$middlewareCalls, &$middlewareResponses): MockResponse {
            ++$middlewareCalls;

            return array_shift($middlewareResponses) ?? new MockResponse('{}');
        });
        $mistralHttp = new MockHttpClient(static function () use (&$mistralCalls, $mistralResponses): MockResponse {
            ++$mistralCalls;

            return array_shift($mistralResponses) ?? new MockResponse('{}');
        });
        // Préférence de source = nom de moteur : le 1er passage /search part avec
        // le param engines, le 2e passage est général (dédup par URL).
        $researchKeyValues = $this->createMock(KeyValueRepository::class);
        $researchKeyValues->method('getValue')->willReturn(['wikipedia']);

        $contextBuilder = new ChatContextBuilder($repository, new ChatMemoryService(
            $em,
            $this->createMock(ChatMessageRepository::class),
            $this->createMock(ChatUserProfileRepository::class),
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new NullLogger(),
        ));

        return new GenerateChatReplyHandler(
            $em,
            new ChatStreamService(
                $em,
                $contextBuilder,
                new ChatResearchService(
                    new ChatMiddlewareClient($middlewareHttp, 'http://127.0.0.1:8090', 'token'),
                    $repository,
                    $researchKeyValues,
                    $contextBuilder,
                ),
                new MistralApiClient($mistralHttp, 'sk-test', 'mistral-large-latest'),
                $proUsage ?? new ChatProUsageService($this->createMock(KeyValueRepository::class)),
            ),
        );
    }
}
