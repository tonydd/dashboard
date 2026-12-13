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
use App\Repository\ChatConversationRepository;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatContextBuilder;
use App\Service\Chat\ChatGenerationCancellation;
use App\Service\Chat\ChatHomeToolsService;
use App\Service\Chat\ChatLocalPipelineService;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\ChatMiddlewarePayloadLog;
use App\Service\Chat\ChatProgressStats;
use App\Service\Chat\ChatProUsageService;
use App\Service\Chat\ChatReplyTokensStats;
use App\Service\Chat\ChatResearchService;
use App\Service\Chat\ChatStreamService;
use App\Service\Chat\ChatToolLoopService;
use App\Service\Chat\InMemoryChatEventBus;
use App\Service\Chat\MistralApiClient;
use App\Service\LocalTransportService;
use App\Service\NotificationQueue;
use App\Service\NotificationRuleManager;
use App\Service\NotificationSources;
use App\Service\WasteCollectionService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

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
            // Évaluation du mode local : « answer », la synthèse suit.
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"decision": "answer", "reason": "suffisant"}']]]])),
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

        // Payloads middleware : ce que le modèle a réellement reçu est conservé
        // sur le message (planification puis synthèse streamée).
        $payloads = $assistantMessage->getMiddlewarePayload();
        self::assertIsArray($payloads, 'Les payloads envoyés au middleware sont conservés.');
        self::assertNotEmpty($payloads);
        $lastCall = end($payloads);
        self::assertSame('local', $lastCall['model']);
        self::assertTrue($lastCall['stream'], 'La synthèse interroge le middleware en streaming.');
        $lastMessage = end($lastCall['messages']);
        self::assertSame('user', $lastMessage['role']);
        self::assertStringContainsString('Bonjour', $lastMessage['content'], 'La question de l\'utilisateur est dans le payload.');
    }

    public function testMiddlewareUnavailableBecomesWaitingAndRedispatchesWithDelay(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('gen-user'));
        $assistantMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setStatus(ChatMessageStatus::Pending);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message, array $stamps = []) use (&$dispatched): Envelope {
            $envelope = new Envelope($message, $stamps);
            $dispatched[] = $envelope;

            return $envelope;
        });

        $handler = $this->buildHandler($assistantMessage, [
            new MockResponse('unavailable', ['http_code' => 503]),
        ], $middlewareCalls, [], $mistralCalls, null, $bus);
        $handler(new GenerateChatReply(42, 7));

        self::assertSame(ChatMessageStatus::Waiting, $assistantMessage->getStatus());
        self::assertSame(ChatStreamService::WAITING_MESSAGE, $assistantMessage->getError());
        self::assertNull($assistantMessage->getFinishedAt(), 'Une requête en attente n\'est pas terminée.');

        self::assertCount(1, $dispatched, 'Le message doit être redispatché pour une nouvelle tentative.');
        $redelivery = $dispatched[0]->getMessage();
        self::assertInstanceOf(GenerateChatReply::class, $redelivery);
        self::assertSame(42, $redelivery->chatMessageId);
        self::assertSame(7, $redelivery->pushDeviceId, 'L\'appareil push est conservé entre les tentatives.');
        self::assertSame(1, $redelivery->attempt);
        self::assertSame(30000, $dispatched[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testWaitingGivesUpAfterMaxAttempts(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('gen-user'));
        $assistantMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setStatus(ChatMessageStatus::Waiting);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $handler = $this->buildHandler($assistantMessage, [
            new MockResponse('unavailable', ['http_code' => 503]),
        ], $middlewareCalls, [], $mistralCalls, null, $bus);
        $handler(new GenerateChatReply(42, null, 30));

        self::assertSame(ChatMessageStatus::Error, $assistantMessage->getStatus());
        self::assertStringContainsString('plusieurs tentatives', (string) $assistantMessage->getError());
        self::assertNotNull($assistantMessage->getFinishedAt());
    }

    public function testWaitingMessageIsAcceptedForGeneration(): void
    {
        // Un message Waiting redispatché doit être régénéré, pas ignoré.
        $conversation = (new ChatConversation())->setUser(new DashboardUser('gen-wait-'))->setTitle('Test');
        $assistantMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setStatus(ChatMessageStatus::Waiting);

        $handler = $this->buildHandler($assistantMessage, [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["Bonjour"]}']]]])),
            new MockResponse(json_encode(['results' => [['title' => 'Wikipedia', 'url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'content' => '…']]])),
            new MockResponse(json_encode(['results' => [['title' => 'Wikipedia', 'url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'content' => '…']]])),
            new MockResponse(json_encode(['extracts' => [['url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'ok' => true, 'text' => 'Texte complet de la page.']]])),
            // Évaluation du mode local : « answer », la synthèse suit.
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"decision": "answer", "reason": "suffisant"}']]]])),
            new MockResponse([
                "data: {\"choices\":[{\"delta\":{\"content\":\"Salut !\"}}]}\n\n",
                "data: [DONE]\n\n",
            ], ['response_headers' => ['Content-Type' => 'text/event-stream']]),
        ]);
        $handler(new GenerateChatReply(42, null, 1));

        self::assertSame(ChatMessageStatus::Done, $assistantMessage->getStatus());
        self::assertSame('Salut !', $assistantMessage->getContent());
    }

    public function testDoneEnqueuesPushToRequestingDeviceOnly(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('gen-push-'))->setTitle('Test');
        $assistantMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setStatus(ChatMessageStatus::Pending);

        $queue = $this->createMock(NotificationQueue::class);
        $queue->expects(self::once())->method('enqueue')->with(
            self::callback(static fn (string $key): bool => preg_match('/^[a-f0-9]{64}$/', $key) === 1),
            'chat',
            'Minichat',
            'Réponse prête.',
            [12],
            '/chat',
        );

        $handler = $this->buildHandler(
            $assistantMessage,
            [
                new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["Bonjour"]}']]]])),
                new MockResponse(json_encode(['results' => [['title' => 'Wikipedia', 'url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'content' => '…']]])),
                new MockResponse(json_encode(['results' => [['title' => 'Wikipedia', 'url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'content' => '…']]])),
                new MockResponse(json_encode(['extracts' => [['url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'ok' => true, 'text' => 'Texte complet de la page.']]])),
                // Évaluation du mode local : « answer », la synthèse suit.
                new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"decision": "answer", "reason": "suffisant"}']]]])),
                new MockResponse([
                    "data: {\"choices\":[{\"delta\":{\"content\":\"Salut !\"}}]}\n\n",
                    "data: [DONE]\n\n",
                ], ['response_headers' => ['Content-Type' => 'text/event-stream']]),
            ],
            $middlewareCalls,
            [],
            $mistralCalls,
            null,
            null,
            $queue,
        );
        $handler(new GenerateChatReply(42, 12));

        self::assertSame(ChatMessageStatus::Done, $assistantMessage->getStatus());
    }

    public function testNoPushEnqueuedWithoutRequestingDevice(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('gen-nopush-'))->setTitle('Test');
        $assistantMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setStatus(ChatMessageStatus::Pending);

        $queue = $this->createMock(NotificationQueue::class);
        $queue->expects(self::never())->method('enqueue');

        $handler = $this->buildHandler(
            $assistantMessage,
            [
                new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["Bonjour"]}']]]])),
                new MockResponse(json_encode(['results' => [['title' => 'Wikipedia', 'url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'content' => '…']]])),
                new MockResponse(json_encode(['results' => [['title' => 'Wikipedia', 'url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'content' => '…']]])),
                new MockResponse(json_encode(['extracts' => [['url' => 'https://fr.wikipedia.org/wiki/Bonjour', 'ok' => true, 'text' => 'Texte complet de la page.']]])),
                // Évaluation du mode local : « answer », la synthèse suit.
                new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"decision": "answer", "reason": "suffisant"}']]]])),
                new MockResponse([
                    "data: {\"choices\":[{\"delta\":{\"content\":\"Salut !\"}}]}\n\n",
                    "data: [DONE]\n\n",
                ], ['response_headers' => ['Content-Type' => 'text/event-stream']]),
            ],
            $middlewareCalls,
            [],
            $mistralCalls,
            null,
            null,
            $queue,
        );
        $handler(new GenerateChatReply(42));

        self::assertSame(ChatMessageStatus::Done, $assistantMessage->getStatus());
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
     * Mode Assistant non exercé ici : mêmes outils maison que
     * ChatToolLoopServiceTest, avec un transport indisponible.
     */
    private function toolLoopService(
        ChatContextBuilder $contextBuilder,
        KeyValueRepository $keyValues,
        ChatMessageRepository $repository,
    ): ChatToolLoopService {
        $client = new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token');
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);
        $transport = new LocalTransportService(new MockHttpClient([]), $keyValues);
        $waste = new WasteCollectionService($keyValues, new NullLogger());
        $sources = new NotificationSources($keyValues, $transport, $waste);

        return new ChatToolLoopService(
            $client,
            new ChatHomeToolsService($keyValues, $transport, $waste, $sources, new NotificationRuleManager($connection, $sources), $connection, $client),
            new ChatResearchService($client, $repository, $keyValues, $contextBuilder, new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues)),
            $contextBuilder,
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
        );
    }

    /**
     * @param MockResponse[] $middlewareResponses Réponses du middleware local
     * @param MockResponse[] $mistralResponses Réponses de l'API Mistral
     * @param list<Envelope> $dispatched Messages redispatchés par le handler
     */
    private function buildHandler(
        ChatMessage $assistantMessage,
        array $middlewareResponses,
        ?int &$middlewareCalls = null,
        array $mistralResponses = [],
        ?int &$mistralCalls = null,
        ?ChatProUsageService $proUsage = null,
        ?MessageBusInterface $bus = null,
        ?NotificationQueue $queue = null,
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

        // Journal partagé des payloads middleware : ChatStreamService y lit ce
        // que les clients ont réellement envoyé pendant la génération.
        $payloadLog = new ChatMiddlewarePayloadLog();

        return new GenerateChatReplyHandler(
            $em,
            new ChatStreamService(
                $em,
                $contextBuilder,
                new ChatResearchService(
                    new ChatMiddlewareClient($middlewareHttp, 'http://127.0.0.1:8090', 'token', new NullLogger(), $payloadLog),
                    $repository,
                    $researchKeyValues,
                    $contextBuilder,
                    new ChatReplyTokensStats($researchKeyValues),
                    new ChatProgressStats($researchKeyValues),
                ),
                new ChatLocalPipelineService(
                    new ChatMiddlewareClient($middlewareHttp, 'http://127.0.0.1:8090', 'token', new NullLogger(), $payloadLog),
                    new ChatResearchService(
                        new ChatMiddlewareClient($middlewareHttp, 'http://127.0.0.1:8090', 'token', new NullLogger(), $payloadLog),
                        $repository,
                        $researchKeyValues,
                        $contextBuilder,
                        new ChatReplyTokensStats($researchKeyValues),
                        new ChatProgressStats($researchKeyValues),
                    ),
                    $contextBuilder,
                    new ChatReplyTokensStats($researchKeyValues),
                    new ChatProgressStats($researchKeyValues),
                ),
                // Mode Assistant non exercé par ces tests : le moteur d'outils
                // maison est branché sur un transport indisponible.
                $this->toolLoopService($contextBuilder, $researchKeyValues, $repository),
                new MistralApiClient($mistralHttp, 'sk-test', 'mistral-large-latest'),
                $proUsage ?? new ChatProUsageService($this->createMock(KeyValueRepository::class)),
                new ChatReplyTokensStats($this->createMock(KeyValueRepository::class)),
                new ChatProgressStats($this->createMock(KeyValueRepository::class)),
                $payloadLog,
                // Signal d'annulation : non armé hors génération réelle.
                new ChatGenerationCancellation(),
            ),
            new InMemoryChatEventBus(),
            $bus ?? $this->createMock(MessageBusInterface::class),
            $queue ?? $this->createMock(NotificationQueue::class),
        );
    }
}
