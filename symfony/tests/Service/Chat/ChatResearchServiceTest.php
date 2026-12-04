<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageLevel;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Enum\KeyValueKey;
use App\Repository\ChatMessageRepository;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\ChatResearchService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatResearchServiceTest extends TestCase
{
    public function testRunPipelinesPlanSearchSynthesizeAndPersistsSources(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('researcher'));
        $userMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::User)
            ->setContent('Quels sont les meilleurs isolants pour des combles en 2026 ?')
            ->setMode('local')
            ->setLevel(ChatMessageLevel::Standard)
            ->setStatus(ChatMessageStatus::Done);
        $assistantMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setContent('')
            ->setMode('local')
            ->setLevel(ChatMessageLevel::Standard)
            ->setStatus(ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->with(KeyValueKey::ChatPriorityEngines)->willReturn(['wikipedia', 'reddit']);

        $requests = [];
        $responses = [
            // 1. planification (chat, niveau fast)
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["isolants combles 2026", "prix ouate de cellulose"]}']]]])),
            // 2. recherche : passage prioritaire (wikipedia,reddit) puis général, par requête
            new MockResponse(json_encode(['results' => [
                ['title' => 'Wikipédia — Isolant', 'url' => 'https://fr.wikipedia.org/wiki/Isolant', 'content' => 'La ouate de cellulose…'],
            ]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Reddit — isolants', 'url' => 'https://reddit.com/r/bricolage/isolants', 'content' => 'Retour d’expérience…'],
            ]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Wikipédia — prix', 'url' => 'https://fr.wikipedia.org/wiki/Prix', 'content' => '…'],
                ['title' => 'Doublon URL', 'url' => 'https://fr.wikipedia.org/wiki/Isolant', 'content' => 'doublon ignoré'],
            ]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Blog — prix', 'url' => 'https://blog.example/prix', 'content' => '…'],
            ]])),
            // 3. synthèse (chat, niveau du message)
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Synthèse citée [1][2].']]]])),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses);
        });
        $client = new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token');
        $service = new ChatResearchService($client, $messagesRepo, $keyValues);

        $result = $service->run($assistantMessage);

        self::assertSame('Synthèse citée [1][2].', $result['content']);
        // Standard : 3 à 5 sources. Ici 2 prioritaires + 2 complément, doublon d'URL ignoré.
        self::assertCount(4, $result['sources']);
        self::assertSame('https://fr.wikipedia.org/wiki/Isolant', $result['sources'][0]['url']);
        self::assertSame('https://reddit.com/r/bricolage/isolants', $result['sources'][1]['url']);
        self::assertSame('https://fr.wikipedia.org/wiki/Prix', $result['sources'][2]['url']);
        self::assertSame('https://blog.example/prix', $result['sources'][3]['url']);
        self::assertSame(
            array_unique(array_column($result['sources'], 'url')),
            array_column($result['sources'], 'url'),
            'Pas de doublon d’URL.',
        );

        // La planification passe par /v1/chat/completions avec level=fast.
        $plan = $requests[0];
        self::assertSame('POST', $plan['method']);
        self::assertStringContainsString('/v1/chat/completions', $plan['url']);
        self::assertSame('fast', json_decode((string) $plan['options']['body'], true)['level']);
        // Les recherches passent par /search avec le param engines au 1er passage.
        $searches = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/search')));
        self::assertNotEmpty($searches);
        $queryOf = static function (array $request): array {
            parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $qs);

            return $qs;
        };
        self::assertSame('wikipedia,reddit', $queryOf($searches[0])['engines'] ?? null);
        self::assertArrayNotHasKey('engines', $queryOf($searches[2]), 'Passage de complément sans restriction de moteurs.');
        // La synthèse garde le niveau du message.
        $synthesis = $requests[count($requests) - 1];
        self::assertSame('standard', json_decode((string) $synthesis['options']['body'], true)['level']);
    }

    public function testFastLevelUsesQuestionAsSingleQueryAndCapsAt3Sources(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('fast-user'));
        $userMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::User)
            ->setContent('Capitale de la France ?')
            ->setMode('local')->setLevel(ChatMessageLevel::Fast)->setStatus(ChatMessageStatus::Done);
        $assistantMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setContent('')->setMode('local')->setLevel(ChatMessageLevel::Fast)->setStatus(ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn(null); // défauts wikipedia,reddit

        $urls = [];
        $responses = [
            // Pas de planification en fast : la question = seule requête, recherche prioritaire.
            new MockResponse(json_encode(['results' => [
                ['title' => 'A', 'url' => 'https://a.example', 'content' => 'a'],
                ['title' => 'B', 'url' => 'https://b.example', 'content' => 'b'],
                ['title' => 'C', 'url' => 'https://c.example', 'content' => 'c'],
                ['title' => 'D', 'url' => 'https://d.example', 'content' => 'd'],
            ]])),
            // synthèse (le cap 3 est atteint dès la 1re recherche : pas de passage général)
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Paris [1].']]]])),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$urls, &$responses): MockResponse {
            $urls[] = $url;
            if (str_contains($url, '/search')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);
                self::assertSame('Capitale de la France ?', $qs['q'] ?? '', 'Mode rapide : la question sert directement de requête.');
            }

            return array_shift($responses);
        });
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues);

        $result = $service->run($assistantMessage);

        self::assertSame('Paris [1].', $result['content']);
        self::assertCount(3, $result['sources'], 'Capacité rapide : 3 sources max.');
        self::assertCount(1, array_filter($urls, static fn ($u) => str_contains($u, '/search')), 'Le complément général est court-circuité une fois le cap atteint.');
    }

    public function testPriorityEnginesDefaultsWhenNothingStored(): void
    {
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn(null);
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('{}'));
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues);

        self::assertSame(['wikipedia', 'reddit'], $service->priorityEngines());
    }
}
