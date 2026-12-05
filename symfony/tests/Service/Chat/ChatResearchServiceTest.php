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
    /**
     * KeyValue mocké : priorités de sources configurables, le reste (prompts,
     * limites de longueur, snapshot) par défaut (null).
     */
    private function keyValues(array $values = []): KeyValueRepository
    {
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturnCallback(
            static fn (KeyValueKey $key): mixed => $values[$key->name] ?? null,
        );

        return $keyValues;
    }

    /** Réponses middleware mockées dans l'ordre : planification, recherches, synthèse. */
    private function httpMock(array &$requests, array $responses): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses);
        });
    }

    private function message(ChatConversation $conversation, ChatMessageRole $role, string $content, ChatMessageStatus $status): ChatMessage
    {
        return (new ChatMessage())
            ->setConversation($conversation)
            ->setRole($role)
            ->setContent($content)
            ->setMode('local')
            ->setLevel(ChatMessageLevel::Standard)
            ->setStatus($status);
    }

    public function testRunPipelinesPlanSearchSynthesizeAndPersistsSources(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('researcher'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'Quels sont les meilleurs isolants pour des combles en 2026 ?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues(['ChatPriorityEngines' => ['wikipedia.org', 'reddit.com']]);

        $requests = [];
        $responses = [
            // 1. planification (profil interne fast) : 2 variantes LLM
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
            // 3. synthèse (niveau du message)
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Synthèse citée [1][2].']]]])),
        ];
        $http = $this->httpMock($requests, $responses);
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

        // La planification passe par /v1/chat/completions avec le profil interne fast.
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
        // La synthèse garde le niveau du message, reçoit la langue impérative,
        // le fallback « sources prioritaires » et la limite courte de première
        // réponse (aucune réponse précédente dans la conversation).
        $synthesis = $requests[count($requests) - 1];
        $synthesisBody = json_decode((string) $synthesis['options']['body'], true);
        self::assertSame('standard', $synthesisBody['level']);
        self::assertStringContainsString('français', $synthesisBody['messages'][0]['content']);
        self::assertStringContainsString('sources françaises', $synthesisBody['messages'][0]['content'], 'Question en français => priorité aux sources françaises.');
        self::assertStringContainsString('wikipedia.org, reddit.com', $synthesisBody['messages'][0]['content'], 'Fallback : sources prioritaires indiquées dans le prompt système.');
        self::assertStringContainsString(
            sprintf('Réponds directement en %d mots maximum', ChatResearchService::DEFAULT_MAX_WORDS_FIRST),
            $synthesisBody['messages'][0]['content'],
            'Première réponse de la conversation => limite courte par défaut.',
        );
        self::assertStringContainsString('LANGUE DE RÉPONSE IMPÉRATIVE : FRANÇAIS', $synthesisBody['messages'][1]['content']);
    }

    public function testEngineNamePreferenceSendsEnginesParamAndReordersLocally(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('eng-user'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'Capitale de la France ?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues(['ChatPriorityEngines' => ['duckduckgo']]);

        $requests = [];
        $responses = [
            // planification : aucune variante => la question reste l'unique requête
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": []}']]]])),
            // 1er passage avec engines=duckduckgo : 4 résultats
            new MockResponse(json_encode(['results' => [
                ['title' => 'A', 'url' => 'https://a.example', 'content' => 'a', 'engine' => 'google cse'],
                ['title' => 'B', 'url' => 'https://b.example', 'content' => 'b', 'engine' => 'duckduckgo'],
                ['title' => 'C', 'url' => 'https://c.example', 'content' => 'c', 'engine' => 'duckduckgo'],
                ['title' => 'D', 'url' => 'https://d.example', 'content' => 'd', 'engine' => 'bing'],
            ]])),
            // 2e passage général (cap 5 non atteint) : 3 résultats de plus
            new MockResponse(json_encode(['results' => [
                ['title' => 'E', 'url' => 'https://e.example', 'content' => 'e', 'engine' => 'google cse'],
                ['title' => 'F', 'url' => 'https://f.example', 'content' => 'f', 'engine' => 'google cse'],
                ['title' => 'G', 'url' => 'https://g.example', 'content' => 'g', 'engine' => 'bing'],
            ]])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Paris [1].']]]])),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues);

        $result = $service->run($assistantMessage);

        self::assertSame('Paris [1].', $result['content']);
        // Tri local : résultats duckduckgo d'abord (ordre d'arrivée conservé), cap 5.
        self::assertCount(5, $result['sources']);
        self::assertSame('https://b.example', $result['sources'][0]['url']);
        self::assertSame('https://c.example', $result['sources'][1]['url']);
        self::assertSame('https://a.example', $result['sources'][2]['url']);

        $searches = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/search')));
        self::assertCount(2, $searches, 'Un passage engines puis un passage général.');
        parse_str((string) parse_url($searches[0]['url'], PHP_URL_QUERY), $qs);
        self::assertSame('duckduckgo', $qs['engines'] ?? null, 'Préférence moteur => param engines envoyé à SearXNG.');
        self::assertSame('Capitale de la France ?', $qs['q'] ?? '');
        parse_str((string) parse_url($searches[1]['url'], PHP_URL_QUERY), $qsGeneral);
        self::assertArrayNotHasKey('engines', $qsGeneral, 'Passage général sans param engines.');
    }

    public function testEnglishQuestionSearchesInEnglishAndPromptsForEnglishAnswer(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('en-user'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'What is the capital of France?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": []}']]]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Paris', 'url' => 'https://en.wikipedia.org/wiki/Paris', 'content' => '…', 'engine' => 'duckduckgo'],
                ['title' => 'France', 'url' => 'https://en.wikipedia.org/wiki/France', 'content' => '…', 'engine' => 'duckduckgo'],
                ['title' => 'Capitals', 'url' => 'https://capitals.example', 'content' => '…', 'engine' => 'bing'],
            ]])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Paris [1].']]]])),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues);

        $result = $service->run($assistantMessage);

        self::assertSame('Paris [1].', $result['content']);
        $search = $requests[1];
        parse_str((string) parse_url($search['url'], PHP_URL_QUERY), $qs);
        self::assertSame('en-US', $qs['language'] ?? null, 'Question en anglais => recherche biaisée en-US.');
        $synthesisBody = json_decode((string) $requests[2]['options']['body'], true);
        self::assertStringContainsString('anglais', $synthesisBody['messages'][0]['content']);
        self::assertStringNotContainsString('sources françaises', $synthesisBody['messages'][0]['content']);
        self::assertStringContainsString('LANGUE DE RÉPONSE IMPÉRATIVE : ANGLAIS', $synthesisBody['messages'][1]['content']);
    }

    public function testFirstReplyUsesShortLimitThenFollowupUsesConfiguredLimit(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('length-user'));
        $keyValues = $this->keyValues(['ChatReplyLength' => ['first' => 50, 'followup' => 500]]);

        // Première réponse : aucun message assistant antérieur => limite « first » (50).
        $firstHistory = [
            $this->message($conversation, ChatMessageRole::User, 'Question initiale', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running),
        ];
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturnCallback(
            fn () => $firstHistory,
        );
        $requests = [];
        $http = $this->httpMock($requests, [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": []}']]]])),
            new MockResponse(json_encode(['results' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Réponse courte.']]]])),
        ]);
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues);
        $assistant = $firstHistory[1];
        $service->run($assistant);
        $body = json_decode((string) $requests[count($requests) - 1]['options']['body'], true);
        self::assertStringContainsString('Réponds directement en 50 mots maximum', $body['messages'][0]['content']);

        // Échange suivant : une réponse antérieure existe => limite « followup » (500).
        $followupHistory = [
            $this->message($conversation, ChatMessageRole::User, 'Question initiale', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, 'Première réponse complète.', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::User, 'Peux-tu approfondir ?', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running),
        ];
        $messagesRepo2 = $this->createMock(ChatMessageRepository::class);
        $messagesRepo2->method('findByConversationOrdered')->willReturnCallback(
            fn () => $followupHistory,
        );
        $requests2 = [];
        $http2 = $this->httpMock($requests2, [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": []}']]]])),
            new MockResponse(json_encode(['results' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Réponse approfondie.']]]])),
        ]);
        $service2 = new ChatResearchService(new ChatMiddlewareClient($http2, 'http://127.0.0.1:8090', 'token'), $messagesRepo2, $keyValues);
        $service2->run($followupHistory[3]);
        $body2 = json_decode((string) $requests2[count($requests2) - 1]['options']['body'], true);
        self::assertStringContainsString('Réponds directement en 500 mots maximum', $body2['messages'][0]['content']);
    }

    public function testConfiguredPromptsOverrideDefaultsViaKeyValue(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('prompt-user'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'Question test ?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues([
            'ChatPromptPlanning' => "Planifie en {language}, format JSON strict.",
            'ChatPromptSynthesisStandard' => "SYNTHÈSE PERSONNALISÉE en {language} ({preferred_sources}). {french_context}{length_rule}",
        ]);

        $requests = [];
        $http = $this->httpMock($requests, [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": []}']]]])),
            new MockResponse(json_encode(['results' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'OK']]]])),
        ]);
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues);
        $service->run($assistantMessage);

        $planBody = json_decode((string) $requests[0]['options']['body'], true);
        self::assertSame('Planifie en français, format JSON strict.', $planBody['messages'][0]['content'], 'Prompt de planification éditable, placeholder {language} remplacé.');

        $synthesisBody = json_decode((string) $requests[2]['options']['body'], true);
        self::assertStringContainsString('SYNTHÈSE PERSONNALISÉE en français', $synthesisBody['messages'][0]['content']);
        self::assertStringContainsString('wikipedia.org, reddit.com', $synthesisBody['messages'][0]['content']);
        self::assertStringContainsString('sources françaises', $synthesisBody['messages'][0]['content'], '{french_context} rempli pour une question en français.');
        self::assertStringContainsString(
            sprintf('Réponds directement en %d mots maximum', ChatResearchService::DEFAULT_MAX_WORDS_FIRST),
            $synthesisBody['messages'][0]['content'],
            '{length_rule} rempli avec la limite de première réponse.',
        );
        self::assertStringNotContainsString('{language}', $synthesisBody['messages'][0]['content']);
        self::assertStringNotContainsString('{length_rule}', $synthesisBody['messages'][0]['content']);
    }

    public function testPriorityEnginesDefaultsWhenNothingStored(): void
    {
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $keyValues = $this->keyValues();
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('{}'));
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues);

        self::assertSame(['wikipedia.org', 'reddit.com'], $service->priorityEngines());
    }
}
