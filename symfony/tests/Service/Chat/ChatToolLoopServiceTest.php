<?php

namespace App\Tests\Service\Chat;

use App\Enum\ChatMessageLevel;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Enum\KeyValueKey;
use App\Repository\ChatConversationRepository;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatContextBuilder;
use App\Service\Chat\ChatConversationSearchService;
use App\Service\Chat\ChatHomeToolsService;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\ChatProgressStats;
use App\Service\Chat\ChatReplyTokensStats;
use App\Service\Chat\ChatResearchService;
use App\Service\Chat\ChatToolLoopService;
use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use App\Service\LocalTransportService;
use App\Service\NotificationRuleManager;
use App\Service\NotificationSources;
use App\Service\WasteCollectionService;

final class ChatToolLoopServiceTest extends TestCase
{
    /**
     * KeyValue mocké : données de la maison (météo) par défaut, le reste null.
     */
    private function keyValues(array $values = []): KeyValueRepository
    {
        $defaults = [
            'Weather' => ['temperatureCelsius' => 12.5, 'observedAt' => '2026-11-27T10:00:00+01:00'],
        ];
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturnCallback(
            static fn (KeyValueKey $key): mixed => ($values[$key->name] ?? $defaults[$key->name] ?? null),
        );

        return $keyValues;
    }

    /** Outils maison branchés sur le KeyValue mocké (services réels, transport indisponible). */
    private function tools(KeyValueRepository $keyValues): ChatHomeToolsService
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);
        $transport = new LocalTransportService(new MockHttpClient([]), $keyValues);
        $waste = new WasteCollectionService($keyValues, new NullLogger());
        $sources = new NotificationSources($keyValues, $transport, $waste);

        return new ChatHomeToolsService($keyValues, $transport, $waste, $sources, new NotificationRuleManager($connection, $sources), $connection, new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'));
    }

    private function contextBuilder(ChatMessageRepository $messagesRepo): ChatContextBuilder
    {
        $memoryService = new ChatMemoryService(
            $this->createMock(\Doctrine\ORM\EntityManagerInterface::class),
            $this->createMock(ChatMessageRepository::class),
            $this->createMock(ChatUserProfileRepository::class),
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new NullLogger(),
        );

        return new ChatContextBuilder($messagesRepo, $memoryService);
    }

    private function service(
        MockHttpClient $http,
        KeyValueRepository $keyValues,
        array $messages,
        ?ChatConversationSearchService $conversationSearch = null,
    ): ChatToolLoopService {
        $client = new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token');
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn($messages);
        $contextBuilder = $this->contextBuilder($messagesRepo);

        return new ChatToolLoopService(
            $client,
            $this->tools($keyValues),
            $conversationSearch ?? $this->conversationSearch(),
            new ChatResearchService($client, $messagesRepo, $keyValues, $contextBuilder, new ChatReplyTokensStats($keyValues), $this->conversationSearch(), new ChatProgressStats($keyValues)),
            $contextBuilder,
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
        );
    }

    private function conversation(): array
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('tooler'));
        $userMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::User)
            ->setContent('Quelle température fait-il dehors ?')
            ->setMode('local')
            ->setLevel(ChatMessageLevel::Assistant)
            ->setStatus(ChatMessageStatus::Done);
        $assistantMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setContent('')
            ->setMode('local')
            ->setLevel(ChatMessageLevel::Assistant)
            ->setStatus(ChatMessageStatus::Running);

        return [$conversation, $userMessage, $assistantMessage];
    }

    /** Réponse chat non streamée (JSON OpenAI). */
    private function chatResponse(string $content): MockResponse
    {
        return new MockResponse(json_encode(['choices' => [['message' => ['content' => $content]]]]));
    }

    /** Réponse SSE streamée (morceaux de réponse finale). */
    private function streamResponse(array $chunks): MockResponse
    {
        $body = '';
        foreach ($chunks as $chunk) {
            $body .= 'data: '.json_encode(['choices' => [['delta' => ['content' => $chunk]]]])."\n\n";
        }
        $body .= "data: [DONE]\n\n";

        return new MockResponse($body, ['response_headers' => ['Content-Type' => 'text/event-stream']]);
    }

    public function testExecutesToolThenStreamsAnswerWithCollectedData(): void
    {
        $requests = [];
        $responses = [
            // 1re décision : consulter la météo
            $this->chatResponse('{"tool": "weather", "args": {}}'),
            // 2e décision : répondre
            $this->chatResponse('{"answer": true, "reason": "donnée disponible"}'),
            // Réponse finale streamée
            $this->streamResponse(['Il fait ', '12,5 °C dehors.']),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = ['url' => $url, 'options' => $options];

            return array_shift($responses);
        });
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();

        $events = [];
        $emit = static function (string $event, array $payload) use (&$events): void {
            $events[] = [$event, $payload];
        };
        $result = $this->service($http, $this->keyValues(), [$userMessage, $assistantMessage])->runWithEvents($assistantMessage, $emit);

        $this->assertSame('Il fait 12,5 °C dehors.', $result['content']);
        $this->assertSame([], $result['sources']);

        // 3 requêtes : 2 décisions + 1 réponse streamée.
        $this->assertCount(3, $requests);
        $bodies = array_map(static fn (array $r): array => json_decode((string) $r['options']['body'], true), $requests);
        $this->assertSame('assistant', $bodies[0]['level']);
        $this->assertFalse($bodies[0]['stream']);
        $this->assertTrue($bodies[2]['stream']);
        // La 2e décision reçoit le résultat de l'outil.
        $secondDecisionPrompt = json_encode($bodies[1]['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('temperatureCelsius', $secondDecisionPrompt);
        $this->assertStringContainsString('12.5', $secondDecisionPrompt);

        // Événements : au moins une étape tools, la synthèse, et les tokens.
        $stages = array_values(array_filter($events, static fn (array $e) => $e[0] === 'stage'));
        $this->assertContains('tools', array_map(static fn (array $e) => $e[1]['stage'], $stages));
        $this->assertContains('synthesis', array_map(static fn (array $e) => $e[1]['stage'], $stages));
        $tokens = array_values(array_filter($events, static fn (array $e) => $e[0] === 'token'));
        $this->assertSame('Il fait ', $tokens[0][1]['text']);
    }

    public function testInvalidDecisionJsonFallsBackToDirectAnswer(): void
    {
        $requests = [];
        $responses = [
            // Décision illisible : repli sur la réponse directe
            $this->chatResponse('Je ne comprends pas le format JSON.'),
            $this->streamResponse(['Réponse directe.']),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = $options;

            return array_shift($responses);
        });
        [, $userMessage, $assistantMessage] = $this->conversation();

        $result = $this->service($http, $this->keyValues(), [$userMessage, $assistantMessage])->runWithEvents($assistantMessage, static function (): void {});

        $this->assertSame('Réponse directe.', $result['content']);
        $this->assertCount(2, $requests);
    }

    public function testUnknownToolStopsTheLoopAndAnswers(): void
    {
        $responses = [
            $this->chatResponse('{"tool": "does_not_exist", "args": {}}'),
            $this->streamResponse(['Réponse partielle.']),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$responses): MockResponse {
            return array_shift($responses);
        });
        [, $userMessage, $assistantMessage] = $this->conversation();

        $result = $this->service($http, $this->keyValues(), [$userMessage, $assistantMessage])->runWithEvents($assistantMessage, static function (): void {});

        $this->assertSame('Réponse partielle.', $result['content']);
    }

    public function testSameToolTwiceStopsTheLoop(): void
    {
        $responses = [
            $this->chatResponse('{"tool": "weather", "args": {}}'),
            // Redemande le même outil : ignoré, réponse finale.
            $this->chatResponse('{"tool": "weather", "args": {}}'),
            $this->streamResponse(['Déjà consulté.']),
        ];
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = $options;

            return array_shift($responses);
        });
        [, $userMessage, $assistantMessage] = $this->conversation();

        $result = $this->service($http, $this->keyValues(), [$userMessage, $assistantMessage])->runWithEvents($assistantMessage, static function (): void {});

        $this->assertSame('Déjà consulté.', $result['content']);
        // 2 décisions + 1 réponse : la 3e décision n'a pas eu lieu.
        $this->assertCount(3, $requests);
    }

    public function testSameToolWithOtherArgumentsRunsAgain(): void
    {
        // Deux sources d'historique dans le même tour : la clé de déduplication
        // porte sur les arguments, le second appel n'est donc pas ignoré.
        $responses = [
            $this->chatResponse('{"tool": "measurements_history", "args": {"source": "solar_production"}}'),
            $this->chatResponse('{"tool": "measurements_history", "args": {"source": "fuel_prices"}}'),
            $this->chatResponse('{"answer": true}'),
            $this->streamResponse(['Deux historiques consultés.']),
        ];
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = $options;

            return array_shift($responses);
        });
        [, $userMessage, $assistantMessage] = $this->conversation();

        $result = $this->service($http, $this->keyValues(), [$userMessage, $assistantMessage])->runWithEvents($assistantMessage, static function (): void {});

        $this->assertSame('Deux historiques consultés.', $result['content']);
        // 3 décisions + 1 réponse streamée.
        $this->assertCount(4, $requests);
        $finalPrompt = json_encode(json_decode((string) $requests[3]['body'], true)['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('solar_production', $finalPrompt);
        $this->assertStringContainsString('fuel_prices', $finalPrompt);
    }

    public function testLoopIsBoundedByMaxSteps(): void
    {
        // 4 décisions demandant chacune un outil différent, puis la boucle
        // s'arrête (budget épuisé) sans 5e décision.
        $toolNames = ['weather', 'room_temperature', 'fuel_prices', 'air_quality'];
        $responses = [];
        foreach ($toolNames as $name) {
            $responses[] = $this->chatResponse(sprintf('{"tool": "%s", "args": {}}', $name));
        }
        $responses[] = $this->streamResponse(['Synthèse finale.']);
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = ['url' => $url, 'options' => $options];

            return array_shift($responses);
        });
        [, $userMessage, $assistantMessage] = $this->conversation();

        $keyValues = $this->keyValues([
            'Heating' => ['rooms' => [['entityId' => 'salon', 'name' => 'Salon', 'temperature' => 20.5]]],
            'Fuel' => ['Gazole' => ['price' => 1.72, 'ts' => '2026-11-27T08:05:00+01:00']],
            'AirQuality' => ['score' => 8.2, 'status' => 'Bonne qualité'],
        ]);
        $result = $this->service($http, $keyValues, [$userMessage, $assistantMessage])->runWithEvents($assistantMessage, static function (): void {});

        $this->assertSame('Synthèse finale.', $result['content']);
        // 4 décisions + 1 réponse streamée, aucune 5e décision.
        $this->assertCount(5, $requests);
        $bodies = array_map(static fn (array $r): array => json_decode((string) $r['options']['body'], true), $requests);
        $finalPrompt = json_encode($bodies[4]['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('weather', $finalPrompt);
        $this->assertStringContainsString('room_temperature', $finalPrompt);
        $this->assertStringContainsString('fuel_prices', $finalPrompt);
        $this->assertStringContainsString('air_quality', $finalPrompt);
    }

    public function testEmptyDecisionFallsBackToDirectAnswer(): void
    {
        // Décision vide (petit modèle qui brûle son budget en raisonnement) :
        // repli sûr sur la réponse directe, pas d'erreur.
        $responses = [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '']]]])),
            $this->streamResponse(['Réponse directe.']),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$responses): MockResponse {
            return array_shift($responses);
        });
        [, $userMessage, $assistantMessage] = $this->conversation();

        $result = $this->service($http, $this->keyValues(), [$userMessage, $assistantMessage])->runWithEvents($assistantMessage, static function (): void {});

        $this->assertSame('Réponse directe.', $result['content']);
    }

    public function testMiddlewareUnavailabilityPropagatesForWaitingState(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            throw new TransportException('Connection refused');
        });
        [, $userMessage, $assistantMessage] = $this->conversation();

        $this->expectException(\App\Exception\ChatMiddlewareException::class);
        $this->service($http, $this->keyValues(), [$userMessage, $assistantMessage])->runWithEvents($assistantMessage, static function (): void {});
    }
    /**
     * Consultation des conversations passées : décision muette (middleware
     * injoignable → aucune consultation) et recherche en base vide. Ces tests
     * n'exercent pas la consultation de l'historique.
     */
    private function conversationSearch(): ChatConversationSearchService
    {
        return new ChatConversationSearchService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            $this->createMock(ChatMessageRepository::class),
            $this->createMock(ChatConversationRepository::class),
            new ChatMemoryService(
                $this->createMock(EntityManagerInterface::class),
                $this->createMock(ChatMessageRepository::class),
                $this->createMock(ChatUserProfileRepository::class),
                new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
                new NullLogger(),
            ),
        );
    }

    /** Consultation des conversations passées renvoyant un extrait de la conversation « Chaudière ». */
    private function conversationSearchWithHit(): ChatConversationSearchService
    {
        $previous = (new ChatConversation())
            ->setUser(new DashboardUser('tooler'))
            ->setTitle('Chaudière')
            ->setUpdatedAt(new \DateTimeImmutable('2024-05-01'));
        $id = new \ReflectionProperty(ChatConversation::class, 'id');
        $id->setAccessible(true);
        $id->setValue($previous, 11);
        $hit = (new ChatMessage())
            ->setConversation($previous)
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent("L'entretien de la chaudière coûte 150 € par an.")
            ->setFinishedAt(new \DateTimeImmutable('2024-05-01'));

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('searchUserHistory')->willReturn([$hit]);

        return new ChatConversationSearchService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            $messages,
            $this->createMock(ChatConversationRepository::class),
            new ChatMemoryService(
                $this->createMock(EntityManagerInterface::class),
                $this->createMock(ChatMessageRepository::class),
                $this->createMock(ChatUserProfileRepository::class),
                new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
                new NullLogger(),
            ),
        );
    }

    public function testPastConversationsToolInjectsExcerptsIntoTheAnswer(): void
    {
        $requests = [];
        $responses = [
            // 1re décision : consulter les conversations passées
            $this->chatResponse('{"tool": "past_conversations", "args": {"query": "entretien chaudière"}}'),
            // 2e décision : répondre
            $this->chatResponse('{"answer": true}'),
            // Réponse finale streamée
            $this->streamResponse(['Voir ', "l'entretien évoqué en mai."]),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = ['url' => $url, 'options' => $options];

            return array_shift($responses);
        });
        [, $userMessage, $assistantMessage] = $this->conversation();

        $result = $this->service($http, $this->keyValues(), [$userMessage, $assistantMessage], $this->conversationSearchWithHit())
            ->runWithEvents($assistantMessage, static function (): void {});

        $this->assertSame("Voir l'entretien évoqué en mai.", $result['content']);
        $bodies = array_map(static fn (array $r): array => json_decode((string) $r['options']['body'], true), $requests);
        $this->assertCount(3, $bodies);
        // L'outil est proposé au modèle dans le prompt de décision…
        $this->assertStringContainsString('past_conversations', json_encode($bodies[0]['messages'], JSON_UNESCAPED_UNICODE));
        // … son résultat est réinjecté dans la décision suivante et dans la réponse finale.
        $this->assertStringContainsString('150 € par an', json_encode($bodies[1]['messages'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('150 € par an', json_encode($bodies[2]['messages'], JSON_UNESCAPED_UNICODE));
    }

}
