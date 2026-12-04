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
        // Préférences = domaines : aucun param `engines` envoyé, tri local sur les hôtes.
        $keyValues->method('getValue')->with(KeyValueKey::ChatPriorityEngines)->willReturn(['wikipedia.org', 'reddit.com']);

        $requests = [];
        $responses = [
            // 1. planification (chat, niveau fast) : 2 variantes LLM
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["isolants combles 2026", "prix ouate de cellulose"]}']]]])),
            // 2. recherche : une requête par query (question originale en 1re)
            new MockResponse(json_encode(['results' => [
                ['title' => 'Blog — prix', 'url' => 'https://blog.example/prix', 'content' => '…', 'engine' => 'duckduckgo'],
                ['title' => 'Wikipédia — Isolant', 'url' => 'https://fr.wikipedia.org/wiki/Isolant', 'content' => 'La ouate de cellulose…', 'engine' => 'google cse'],
            ]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Reddit — isolants', 'url' => 'https://www.reddit.com/r/bricolage/isolants', 'content' => 'Retour d’expérience…', 'engine' => 'duckduckgo'],
                ['title' => 'Doublon URL', 'url' => 'https://fr.wikipedia.org/wiki/Isolant', 'content' => 'doublon ignoré', 'engine' => 'google cse'],
            ]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Actu — ouate', 'url' => 'https://actu.example/ouate', 'content' => '…', 'engine' => 'google cse'],
                ['title' => 'Wikipédia — prix', 'url' => 'https://fr.wikipedia.org/wiki/Prix', 'content' => '…', 'engine' => 'duckduckgo'],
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
        // Standard : 5 sources max, triées avec les domaines prioritaires d'abord
        // (wikipedia.org, reddit.com) puis le reste ; doublon d'URL ignoré.
        self::assertCount(5, $result['sources']);
        self::assertSame('https://fr.wikipedia.org/wiki/Isolant', $result['sources'][0]['url']);
        self::assertSame('https://www.reddit.com/r/bricolage/isolants', $result['sources'][1]['url']);
        self::assertSame('https://fr.wikipedia.org/wiki/Prix', $result['sources'][2]['url']);
        self::assertSame('https://blog.example/prix', $result['sources'][3]['url']);
        self::assertSame('https://actu.example/ouate', $result['sources'][4]['url']);
        self::assertSame(
            array_unique(array_column($result['sources'], 'url')),
            array_column($result['sources'], 'url'),
            'Pas de doublon d’URL.',
        );

        // La planification passe par /v1/chat/completions avec level=fast.
        $plan = $requests[0];
        self::assertSame('POST', $plan['method']);
        self::assertStringContainsString('/v1/chat/completions', $plan['url']);
        $planBody = json_decode((string) $plan['options']['body'], true);
        self::assertSame('fast', $planBody['level']);
        self::assertStringContainsString('français', $planBody['messages'][0]['content'], 'Prompt de planification dans la langue de la question.');
        self::assertStringContainsString('pays', $planBody['messages'][0]['content'], 'Le planificateur doit conserver le contexte géographique.');
        // Une recherche par requête, sans param engines (préférences = domaines).
        $searches = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/search')));
        self::assertCount(3, $searches);
        $queryOf = static function (array $request): array {
            parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $qs);

            return $qs;
        };
        foreach ($searches as $search) {
            self::assertArrayNotHasKey('engines', $queryOf($search), 'Préférences domaine => pas de param engines.');
            self::assertSame('fr-FR', $queryOf($search)['language'] ?? null, 'Param language=fr-FR sur chaque recherche.');
        }
        // La question originale est toujours la 1re requête recherchée.
        self::assertSame('Quels sont les meilleurs isolants pour des combles en 2026 ?', $queryOf($searches[0])['q']);
        // La synthèse garde le niveau du message, reçoit la langue impérative et
        // le fallback « sources prioritaires » dans le prompt système.
        $synthesis = $requests[count($requests) - 1];
        $synthesisBody = json_decode((string) $synthesis['options']['body'], true);
        self::assertSame('standard', $synthesisBody['level']);
        self::assertStringContainsString('français', $synthesisBody['messages'][0]['content']);
        self::assertStringContainsString('sources françaises', $synthesisBody['messages'][0]['content'], 'Question en français => priorité aux sources françaises.');
        self::assertStringContainsString('wikipedia.org, reddit.com', $synthesisBody['messages'][0]['content'], 'Fallback : sources prioritaires indiquées dans le prompt système.');
        self::assertStringContainsString('LANGUE DE RÉPONSE IMPÉRATIVE : FRANÇAIS', $synthesisBody['messages'][1]['content']);
    }

    public function testEngineNamePreferenceSendsEnginesParamAndReordersLocally(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('eng-user'));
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
        $keyValues->method('getValue')->willReturn(['duckduckgo']); // nom de moteur => param engines

        $requests = [];
        $responses = [
            // 1er passage avec engines=duckduckgo : 4 résultats => cap fast (3) atteint, pas de 2e passage.
            new MockResponse(json_encode(['results' => [
                ['title' => 'A', 'url' => 'https://a.example', 'content' => 'a', 'engine' => 'google cse'],
                ['title' => 'B', 'url' => 'https://b.example', 'content' => 'b', 'engine' => 'duckduckgo'],
                ['title' => 'C', 'url' => 'https://c.example', 'content' => 'c', 'engine' => 'duckduckgo'],
                ['title' => 'D', 'url' => 'https://d.example', 'content' => 'd', 'engine' => 'bing'],
            ]])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Paris [1].']]]])),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses);
        });
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues);

        $result = $service->run($assistantMessage);

        self::assertSame('Paris [1].', $result['content']);
        // Tri local : résultats duckduckgo d'abord (ordre d'arrivée conservé), cap 3.
        self::assertCount(3, $result['sources']);
        self::assertSame('https://b.example', $result['sources'][0]['url']);
        self::assertSame('https://c.example', $result['sources'][1]['url']);
        self::assertSame('https://a.example', $result['sources'][2]['url']);

        $searches = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/search')));
        self::assertCount(1, $searches, 'Le 2e passage général est court-circuité une fois le cap atteint.');
        parse_str((string) parse_url($searches[0]['url'], PHP_URL_QUERY), $qs);
        self::assertSame('duckduckgo', $qs['engines'] ?? null, 'Préférence moteur => param engines envoyé à SearXNG.');
        self::assertSame('Capitale de la France ?', $qs['q'] ?? '', 'Mode rapide : la question sert directement de requête.');
        self::assertSame('fr-FR', $qs['language'] ?? null, 'Mode rapide : recherche biaisée vers le français.');
    }

    public function testEnglishQuestionSearchesInEnglishAndPromptsForEnglishAnswer(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('en-user'));
        $userMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::User)
            ->setContent('What is the capital of France?')
            ->setMode('local')->setLevel(ChatMessageLevel::Fast)->setStatus(ChatMessageStatus::Done);
        $assistantMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setContent('')->setMode('local')->setLevel(ChatMessageLevel::Fast)->setStatus(ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn(null);

        $requests = [];
        $responses = [
            // 3 résultats dès la 1re recherche : le cap fast (3 sources) est atteint.
            new MockResponse(json_encode(['results' => [
                ['title' => 'Paris', 'url' => 'https://en.wikipedia.org/wiki/Paris', 'content' => '…', 'engine' => 'duckduckgo'],
                ['title' => 'France', 'url' => 'https://en.wikipedia.org/wiki/France', 'content' => '…', 'engine' => 'duckduckgo'],
                ['title' => 'Capitals', 'url' => 'https://capitals.example', 'content' => '…', 'engine' => 'bing'],
            ]])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Paris [1].']]]])),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses);
        });
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues);

        $result = $service->run($assistantMessage);

        self::assertSame('Paris [1].', $result['content']);
        $search = $requests[0];
        parse_str((string) parse_url($search['url'], PHP_URL_QUERY), $qs);
        self::assertSame('en-US', $qs['language'] ?? null, 'Question en anglais => recherche biaisée en-US.');
        $synthesisBody = json_decode((string) $requests[1]['options']['body'], true);
        self::assertStringContainsString('anglais', $synthesisBody['messages'][0]['content']);
        self::assertStringNotContainsString('sources françaises', $synthesisBody['messages'][0]['content']);
        self::assertStringContainsString('LANGUE DE RÉPONSE IMPÉRATIVE : ANGLAIS', $synthesisBody['messages'][1]['content']);
    }

    public function testPriorityEnginesDefaultsWhenNothingStored(): void
    {
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturn(null);
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('{}'));
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues);

        self::assertSame(['wikipedia.org', 'reddit.com'], $service->priorityEngines());
    }
}
