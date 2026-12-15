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
use App\Repository\ChatUserProfileRepository;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatContextBuilder;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\ChatProgressStats;
use App\Service\Chat\ChatReplyTokensStats;
use App\Service\Chat\ChatResearchService;
use App\Service\Chat\MetaEngine\ChatMetaEngineInterface;
use App\Service\Chat\MetaEngine\ChatMetaEngineRegistry;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatResearchServiceTest extends TestCase
{
    /**
     * KeyValue mocké : priorités de sources configurables, le reste (limites de
     * longueur, snapshot) par défaut (null). Les prompts système ne sont plus
     * lus en KeyValue : ils sont figés dans le service.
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

    private function contextBuilder(ChatMessageRepository $messagesRepo, ?ChatMessageRepository $memoryRepo = null): ChatContextBuilder
    {
        $memoryService = new ChatMemoryService(
            $this->createMock(EntityManagerInterface::class),
            $memoryRepo ?? $this->createMock(ChatMessageRepository::class),
            $this->createMock(ChatUserProfileRepository::class),
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new NullLogger(),
        );

        return new ChatContextBuilder($messagesRepo, $memoryService);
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
            // 3. extraction plein texte des 3 meilleures sources (niveau standard)
            new MockResponse(json_encode(['extracts' => [
                ['url' => 'https://fr.wikipedia.org/wiki/Isolant', 'ok' => true, 'text' => 'TEXTE COMPLET ISOLANT'],
                ['url' => 'https://www.reddit.com/r/bricolage/isolants', 'ok' => false],
                ['url' => 'https://fr.wikipedia.org/wiki/Prix', 'ok' => true, 'text' => 'TEXTE COMPLET PRIX'],
            ]])),
            // 4. synthèse (niveau du message)
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Synthèse citée [1][2] et [7] ?']]]])),
        ];
        $http = $this->httpMock($requests, $responses);
        $client = new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token');
        $service = new ChatResearchService($client, $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));

        $result = $service->run($assistantMessage);

        // Citation hors bornes ([7] avec 5 sources) retirée du texte final.
        self::assertSame('Synthèse citée [1][2] et  ?', $result['content']);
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
            'LONGUEUR DE RÉPONSE IMPÉRATIVE : '.sprintf('Réponds directement en %d mots maximum', ChatResearchService::DEFAULT_MAX_WORDS_FIRST),
            $synthesisBody['messages'][array_key_last($synthesisBody['messages'])]['content'],
            'Première réponse de la conversation => limite courte en fin de message user.',
        );
        self::assertStringNotContainsString('mots maximum', $synthesisBody['messages'][0]['content'], 'Règle de longueur hors du system prompt.');
        self::assertStringContainsString('LANGUE DE RÉPONSE IMPÉRATIVE : FRANÇAIS', $synthesisBody['messages'][1]['content']);

        // Extraction plein texte : POST /extract avec les 3 meilleures URLs
        // (niveau standard), le texte extrait remplace l'extrait du moteur,
        // une URL en échec retombe sur l'extrait SearXNG.
        $extracts = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/extract')));
        self::assertCount(1, $extracts, 'Une seule requête d\'extraction plein texte.');
        $extractBody = json_decode((string) $extracts[0]['options']['body'], true);
        self::assertSame([
            'https://fr.wikipedia.org/wiki/Isolant',
            'https://www.reddit.com/r/bricolage/isolants',
            'https://fr.wikipedia.org/wiki/Prix',
        ], $extractBody['urls'], 'Extraction des 3 meilleures sources du niveau standard.');
        self::assertStringContainsString('TEXTE COMPLET ISOLANT', $synthesisBody['messages'][1]['content'], 'Texte extrait injecté à la place de l\'extrait SearXNG.');
        self::assertStringContainsString('TEXTE COMPLET PRIX', $synthesisBody['messages'][1]['content']);
        // Source restée au stade du snippet alors que d'autres pages ont été
        // lues en entier : seule sa référence est envoyée, son texte n'apporte
        // pas de matière à la réponse.
        self::assertStringContainsString('[2] Reddit — isolants — https://www.reddit.com/r/bricolage/isolants', $synthesisBody['messages'][1]['content']);
        self::assertStringNotContainsString('Retour d’expérience…', $synthesisBody['messages'][1]['content'], 'Snippet écarté quand des extraits pleine page existent.');
        // Le plafond de tokens du niveau est transmis à la requête.
        self::assertSame(1536, $synthesisBody['max_tokens'], 'max_tokens = plafond du niveau standard, pas une constante.');
    }

    /** Service sans HTTP ni base : pour tester le seul rendu du bloc sources. */
    private function sourceBlocksService(): ChatResearchService
    {
        $keyValues = $this->keyValues();
        $messagesRepo = $this->createMock(ChatMessageRepository::class);

        return new ChatResearchService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $keyValues,
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
        );
    }

    public function testSourceBlocksSkipPagesNotReadInFull(): void
    {
        $sources = [
            ['id' => 1, 'title' => 'Page lue', 'url' => 'https://lue.example/a', 'content' => 'TEXTE COMPLET LUE', 'extracted' => true],
            ['id' => 2, 'title' => 'Snippet seul', 'url' => 'https://snippet.example/b', 'content' => 'extrait de moteur'],
        ];

        $blocks = $this->sourceBlocksService()->sourceBlocks($sources, ChatMessageLevel::Standard);

        self::assertStringContainsString("[1] Page lue — https://lue.example/a\nTEXTE COMPLET LUE", $blocks);
        // La numérotation est conservée : les citations [n] pointent la bonne
        // source affichée sous le message.
        self::assertStringContainsString("[2] Snippet seul — https://snippet.example/b\n(page non consultée", $blocks);
        self::assertStringNotContainsString('extrait de moteur', $blocks, 'Snippet écarté : la page n\'a pas été lue en entier.');
    }

    public function testSourceBlocksKeepSnippetsWhenNoPageCouldBeRead(): void
    {
        $sources = [
            ['id' => 1, 'title' => 'A', 'url' => 'https://a.example', 'content' => 'extrait A'],
            ['id' => 2, 'title' => 'B', 'url' => 'https://b.example', 'content' => 'extrait B'],
        ];

        $blocks = $this->sourceBlocksService()->sourceBlocks($sources, ChatMessageLevel::Standard);

        // Extraction indisponible : les snippets sont la seule matière.
        self::assertStringContainsString('extrait A', $blocks);
        self::assertStringContainsString('extrait B', $blocks);
        self::assertStringNotContainsString('page non consultée', $blocks);
    }

    public function testSourceBlocksAreBoundedByLevelBudget(): void
    {
        $sources = [];
        for ($i = 1; $i <= 20; ++$i) {
            $sources[] = [
                'id' => $i,
                'title' => 'Source '.$i,
                'url' => 'https://s'.$i.'.example',
                'content' => str_repeat('x', 3000),
                'extracted' => true,
            ];
        }

        $blocks = $this->sourceBlocksService()->sourceBlocks($sources, ChatMessageLevel::Deep);

        // 20 × 3000 caractères = 60 000 : le bloc reste sous le budget du niveau
        // (24 000) augmenté des lignes de référence des sources écartées.
        self::assertLessThan(40000, mb_strlen($blocks), 'Bloc sources plafonné.');
        self::assertStringContainsString(' […]', $blocks, 'La source qui dépasse le budget est coupée.');
        self::assertStringContainsString("[20] Source 20 — https://s20.example\n(page non consultée", $blocks, 'Les dernières sources passent en référence seule, numérotation intacte.');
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
            // planification : le modèle replanifie la question elle-même, donc
            // une seule requête après dédoublonnage
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["Capitale de la France ?"]}']]]])),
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
            // extraction plein texte (3 meilleures sources)
            new MockResponse(json_encode(['extracts' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Paris [1].']]]])),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));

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

    public function testAlwaysFrenchSearchAndAnswerWhateverThePromptLanguage(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('en-user'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'What is the capital of France?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["What is the capital of France?"]}']]]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Paris', 'url' => 'https://en.wikipedia.org/wiki/Paris', 'content' => '…', 'engine' => 'duckduckgo'],
                ['title' => 'France', 'url' => 'https://en.wikipedia.org/wiki/France', 'content' => '…', 'engine' => 'duckduckgo'],
                ['title' => 'Capitals', 'url' => 'https://capitals.example', 'content' => '…', 'engine' => 'bing'],
            ]])),
            new MockResponse(json_encode(['extracts' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Paris [1].']]]])),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));

        $result = $service->run($assistantMessage);

        self::assertSame('Paris [1].', $result['content']);
        $search = $requests[1];
        parse_str((string) parse_url($search['url'], PHP_URL_QUERY), $qs);
        self::assertSame('fr-FR', $qs['language'] ?? null, 'Le Minichat est francophone : recherche toujours biaisée fr-FR.');
        $synthesisBody = json_decode((string) $requests[3]['options']['body'], true);
        self::assertStringContainsString('français', $synthesisBody['messages'][0]['content']);
        self::assertStringContainsString('sources françaises', $synthesisBody['messages'][0]['content']);
        self::assertStringContainsString('LANGUE DE RÉPONSE IMPÉRATIVE : FRANÇAIS', $synthesisBody['messages'][1]['content']);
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
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["Question initiale"]}']]]])),
            new MockResponse(json_encode(['results' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Réponse courte.']]]])),
        ]);
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));
        $assistant = $firstHistory[1];
        $service->run($assistant);
        $body = json_decode((string) $requests[count($requests) - 1]['options']['body'], true);
        self::assertStringContainsString('Réponds directement en 50 mots maximum', $body['messages'][array_key_last($body['messages'])]['content']);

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
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["précisions sur la question initiale"]}']]]])),
            new MockResponse(json_encode(['results' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Réponse approfondie.']]]])),
        ]);
        $service2 = new ChatResearchService(new ChatMiddlewareClient($http2, 'http://127.0.0.1:8090', 'token'), $messagesRepo2, $keyValues, $this->contextBuilder($messagesRepo2), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));
        $service2->run($followupHistory[3]);
        $body2 = json_decode((string) $requests2[count($requests2) - 1]['options']['body'], true);
        self::assertStringContainsString('Réponds directement en 500 mots maximum', $body2['messages'][array_key_last($body2['messages'])]['content'], 'Limite « followup » en fin de message user.');
        self::assertSame($body['messages'][0]['content'], $body2['messages'][0]['content'], 'System identique entre première réponse et relance (cache KV).');
    }

    public function testBuiltInPromptsSubstitutePlaceholders(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('prompt-user'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'Question test ?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $http = $this->httpMock($requests, [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["Question test ?"]}']]]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Source', 'url' => 'https://source.example', 'content' => 'Extrait.', 'engine' => 'duckduckgo'],
            ]])),
            new MockResponse(json_encode(['extracts' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'OK']]]])),
        ]);
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));
        $service->run($assistantMessage);

        // Prompts figés dans le code : placeholders substitués, aucune surcharge.
        $plan = json_decode((string) $requests[0]['options']['body'], true)['messages'][0]['content'];
        self::assertStringStartsWith('Tu décides quelles recherches web sont nécessaires', $plan);
        self::assertStringContainsString('en français', $plan, '{language} substitué.');
        self::assertStringNotContainsString('{language}', $plan);

        $synthesisBody = json_decode((string) $requests[3]['options']['body'], true);
        $synthesis = $synthesisBody['messages'][0]['content'];
        self::assertStringStartsWith('Tu es un assistant de recherche web.', $synthesis);
        self::assertStringContainsString('wikipedia.org, reddit.com', $synthesis, '{preferred_sources} substitué.');
        self::assertStringContainsString('sources françaises', $synthesis, '{french_context} rempli pour une question en français.');
        self::assertStringNotContainsString('{length_rule}', $synthesis);
        self::assertStringNotContainsString('mots maximum', $synthesis, 'La règle de longueur n\'est plus dans le system.');
        self::assertStringContainsString(
            'LONGUEUR DE RÉPONSE IMPÉRATIVE : '.sprintf('Réponds directement en %d mots maximum', ChatResearchService::DEFAULT_MAX_WORDS_FIRST),
            $synthesisBody['messages'][array_key_last($synthesisBody['messages'])]['content'],
            'Limite de première réponse portée par le message user.',
        );
    }

    public function testCleanCitationsStripsTrailingSourceListAlreadyDisplayedUnderTheReply(): void
    {
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $keyValues = $this->keyValues();
        $service = new ChatResearchService(new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));

        self::assertSame(
            'La ouate de cellulose est la moins chère [1].',
            $service->cleanCitations(
                "La ouate de cellulose est la moins chère [1].\n\n**Sources :**\n- [1] Wikipédia — Isolant — https://fr.wikipedia.org/wiki/Isolant\n- [2] Blog — Prix — https://blog.example/prix",
                2,
            ),
        );

        // Variante condensée sur une seule ligne.
        self::assertSame(
            'Réponse [1].',
            $service->cleanCitations("Réponse [1].\n\nSources : [1] Wikipédia — https://fr.wikipedia.org/wiki/Isolant", 2),
        );

        // Une fin de réponse en prose ou une section « Limites » n'est pas touchée.
        foreach ([
            'Réponse [1].',
            "Réponse [1].\n\n## Limites et points à vérifier\n- Le prix varie selon la région.",
        ] as $kept) {
            self::assertSame($kept, $service->cleanCitations($kept, 2));
        }

        // Aucune source affichée (réponse directe) : rien n'est retiré.
        self::assertSame(
            "Réponse.\n\nSources : mes connaissances",
            $service->cleanCitations("Réponse.\n\nSources : mes connaissances", 0),
        );
    }

    public function testCleanCitationsStripsModelSourceListVariants(): void
    {
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $keyValues = $this->keyValues();
        $service = new ChatResearchService(new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));

        // Variantes produites par les petits modèles : entrées en gras, titres
        // voisins, entrées sans numéro (simple lien markdown).
        foreach ([
            "Réponse [1].\n\n**Sources consultées :**\n- **[1]** Wikipédia — Isolant — https://fr.wikipedia.org/wiki/Isolant\n- **[2]** Blog — Prix — https://blog.example/prix",
            "Réponse [1].\n\n### Références et liens\n- [Wikipédia — Isolant](https://fr.wikipedia.org/wiki/Isolant)\n- [Blog — Prix](https://blog.example/prix)",
            "Réponse [1].\n\nSources citées :\n1. Wikipédia — Isolant — https://fr.wikipedia.org/wiki/Isolant",
        ] as $withSources) {
            self::assertSame('Réponse [1].', trim($service->cleanCitations($withSources, 2)));
        }
    }

    public function testRunKeepsTheWholeAnswerBeyondTheConfiguredWordLimit(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('limited'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'Quel isolant choisir ?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        // Niveau « Recherche » limité à 6 mots pour la première réponse : la
        // consigne part dans le prompt, mais la réponse n'est jamais recoupée
        // après coup (le texte streamé et le texte persisté restent identiques).
        $keyValues = $this->keyValues(['ChatReplyLengthProfiles' => ['standard' => ['first' => 6, 'followup' => 300]]]);

        $requests = [];
        $responses = [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["isolant"]}']]]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Wikipédia — Isolant', 'url' => 'https://fr.wikipedia.org/wiki/Isolant', 'content' => 'Extrait.', 'engine' => 'duckduckgo'],
            ]])),
            // Recherche de la question d'origine, puis extraction plein texte.
            new MockResponse(json_encode(['results' => []])),
            new MockResponse(json_encode(['extracts' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Phrase une [1]. Phrase deux [1]. Phrase trois [1].']]]])),
        ];
        $service = new ChatResearchService(new ChatMiddlewareClient($this->httpMock($requests, $responses), 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));

        $result = $service->run($assistantMessage);

        self::assertSame('Phrase une [1]. Phrase deux [1]. Phrase trois [1].', $result['content']);
    }

    public function testPriorityEnginesDefaultsWhenNothingStored(): void
    {
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $keyValues = $this->keyValues();
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('{}'));
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));

        self::assertSame(['wikipedia.org', 'reddit.com'], $service->priorityEngines());
    }

    public function testSynthesisSendsPriorTurnsAsRealMessagesInsteadOfTextDump(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('synth-user'));
        $history = [
            $this->message($conversation, ChatMessageRole::User, 'Question initiale', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, 'Première réponse complète.', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::User, 'Peux-tu approfondir ?', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running),
        ];

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn($history);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            // Planification : une requête => la recherche a lieu (le test vérifie
            // la synthèse avec sources et historique)
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["précisions sur la question initiale"]}']]]])),
            // Recherche : une source (liste vide = réponse directe sans sources)
            new MockResponse(json_encode(['results' => [
                ['title' => 'Précisions', 'url' => 'https://precisions.example', 'content' => 'Contenu utile.', 'engine' => 'duckduckgo'],
            ]])),
            // Extraction plein texte (best effort)
            new MockResponse(json_encode(['extracts' => []])),
            // Synthèse
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Réponse synthétisée.']]]])),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = new ChatResearchService(
            new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $keyValues,
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
        );

        $service->run($history[3]);

        // Vérifier le payload de synthèse (dernière requête)
        $synthesis = $requests[count($requests) - 1];
        $synthesisBody = json_decode((string) $synthesis['options']['body'], true);

        // messages[0] = system
        self::assertSame('system', $synthesisBody['messages'][0]['role']);

        // messages[1] = user / « Question initiale » (premier tour réel)
        self::assertSame('user', $synthesisBody['messages'][1]['role']);
        self::assertSame('Question initiale', $synthesisBody['messages'][1]['content']);

        // messages[2] = assistant / « Première réponse complète. » (deuxième tour réel)
        self::assertSame('assistant', $synthesisBody['messages'][2]['role']);
        self::assertSame('Première réponse complète.', $synthesisBody['messages'][2]['content']);

        // Le dernier message = user avec la question courante + sources
        $last = $synthesisBody['messages'][count($synthesisBody['messages']) - 1];
        self::assertSame('user', $last['role']);
        self::assertStringContainsString('Peux-tu approfondir ?', $last['content']);
        self::assertStringContainsString('SOURCES ET EXTRAITS', $last['content']);

        // La chaîne « HISTORIQUE DE LA CONVERSATION » n'apparaît nulle part
        foreach ($synthesisBody['messages'] as $msg) {
            self::assertStringNotContainsString('HISTORIQUE DE LA CONVERSATION', $msg['content']);
        }

        // Aucun contenu vide
        foreach ($synthesisBody['messages'] as $msg) {
            self::assertNotEmpty(trim($msg['content']), 'Aucun message à contenu vide.');
        }

        // La question courante n'est pas dupliquée dans les tours intermédiaires
        for ($i = 1; $i < count($synthesisBody['messages']) - 1; ++$i) {
            self::assertStringNotContainsString(
                'Peux-tu approfondir ?',
                $synthesisBody['messages'][$i]['content'],
                'La question courante ne figure pas dans les tours intermédiaires.',
            );
        }
    }

    public function testSearchWebCapsSourcesPerDomain(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('domain-cap-user'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'Concurrence des Assurances ?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["Concurrence des Assurances ?"]}']]]])),
            // Un seul moteur renvoie 5 résultats du même domaine : le cap par
            // domaine (2) doit diversifier la sélection.
            new MockResponse(json_encode(['results' => [
                ['title' => 'A1', 'url' => 'https://meme-domain.example/a1', 'content' => 'a1', 'engine' => 'duckduckgo'],
                ['title' => 'A2', 'url' => 'https://meme-domain.example/a2', 'content' => 'a2', 'engine' => 'duckduckgo'],
                ['title' => 'A3', 'url' => 'https://meme-domain.example/a3', 'content' => 'a3', 'engine' => 'duckduckgo'],
                ['title' => 'B1', 'url' => 'https://autre-domain.example/b1', 'content' => 'b1', 'engine' => 'bing'],
                ['title' => 'B2', 'url' => 'https://autre-domain.example/b2', 'content' => 'b2', 'engine' => 'bing'],
                ['title' => 'C1', 'url' => 'https://troisieme.example/c1', 'content' => 'c1', 'engine' => 'qwant'],
            ]])),
            new MockResponse(json_encode(['extracts' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'OK [1][2].']]]])),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = new ChatResearchService(new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'), $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));

        $result = $service->run($assistantMessage);

        $hosts = array_map(
            static fn (array $source): string => (string) parse_url($source['url'], PHP_URL_HOST),
            $result['sources'],
        );
        self::assertSame('OK [1][2].', $result['content']);
        self::assertCount(5, $result['sources'], 'Le 3e résultat du domaine saturé est remplacé par les suivants.');
        self::assertSame(['meme-domain.example', 'meme-domain.example', 'autre-domain.example', 'autre-domain.example', 'troisieme.example'], $hosts);
    }

    public function testPlanningReceivesRecentConversationContext(): void
    {
        /* ----- Avec historique antérieur ----- */
        $conversation = (new ChatConversation())->setUser(new DashboardUser('plan-user'));
        $history = [
            $this->message($conversation, ChatMessageRole::User, 'Question précédente ?', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, 'Réponse de l\'assistant à la question précédente.', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::User, 'Peux-tu approfondir ?', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running),
        ];

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn($history);
        $keyValues = $this->keyValues();

        $requests = [];
        $http = $this->httpMock($requests, [
            // Planification seule + réponse directe (aucune recherche)
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": []}']]]])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'OK.']]]])),
        ]);
        $service = new ChatResearchService(
            new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $keyValues,
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
        );

        $service->run($history[3]);

        // La première requête est la planification (POST /v1/chat/completions,
        // level=fast_low sur une relance : raisonnement léger pour décider)
        $plan = $requests[0];
        self::assertSame('POST', $plan['method']);
        self::assertStringContainsString('/v1/chat/completions', $plan['url']);
        $planBody = json_decode((string) $plan['options']['body'], true);
        self::assertSame('fast_low', $planBody['level']);
        self::assertStringContainsString('liste vide', $planBody['messages'][0]['content'], 'Prompt de planification des relances : une liste vide est autorisée.');

        // Le message user contient le contexte récent
        $planUser = $planBody['messages'][1]['content'];
        self::assertStringContainsString('CONTEXTE RÉCENT DE LA CONVERSATION :', $planUser);
        self::assertStringContainsString('Assistant (extrait) :', $planUser);
        self::assertStringContainsString('QUESTION :', $planUser);
        self::assertStringContainsString('Peux-tu approfondir ?', $planUser);

        // La question courante n'apparaît qu'une seule fois dans le message user de planification
        self::assertSame(
            1,
            substr_count($planUser, 'Peux-tu approfondir ?'),
            'La question courante n\'apparaît qu\'une seule fois dans le message de planification.',
        );

        /* ----- Sans historique antérieur : la question seule ----- */
        $conversation2 = (new ChatConversation())->setUser(new DashboardUser('plan-user-2'));
        $history2 = [
            $this->message($conversation2, ChatMessageRole::User, 'Ma question ?', ChatMessageStatus::Done),
            $this->message($conversation2, ChatMessageRole::Assistant, '', ChatMessageStatus::Running),
        ];

        $messagesRepo2 = $this->createMock(ChatMessageRepository::class);
        $messagesRepo2->method('findByConversationOrdered')->willReturn($history2);
        $keyValues2 = $this->keyValues();

        $requests2 = [];
        $http2 = $this->httpMock($requests2, [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["Ma question ?"]}']]]])),
            new MockResponse(json_encode(['results' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'OK.']]]])),
        ]);
        $service2 = new ChatResearchService(
            new ChatMiddlewareClient($http2, 'http://127.0.0.1:8090', 'token'),
            $messagesRepo2,
            $keyValues2,
            $this->contextBuilder($messagesRepo2),
            new ChatReplyTokensStats($keyValues2),
            new ChatProgressStats($keyValues2),
        );

        $service2->run($history2[1]);

        $plan2 = $requests2[0];
        $planBody2 = json_decode((string) $plan2['options']['body'], true);
        // Sans historique, le message user est la question seule
        self::assertSame('Ma question ?', $planBody2['messages'][1]['content']);
        self::assertStringNotContainsString('CONTEXTE RÉCENT', $planBody2['messages'][1]['content']);
    }

    public function testFollowupWithoutSearchAnswersDirectlyAndSkipsSearxng(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('direct-user'));
        $history = [
            $this->message($conversation, ChatMessageRole::User, 'Quels sont les meilleurs isolants pour des combles ?', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, 'La ouate de cellulose et la laine de bois…', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::User, 'Peux-tu approfondir ?', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running),
        ];

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn($history);
        $keyValues = $this->keyValues(['ChatReplyLength' => ['first' => 120, 'followup' => 300]]);

        $requests = [];
        $http = $this->httpMock($requests, [
            // Planification (relance) : décision explicite « pas de recherche »
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": []}']]]])),
            // Réponse directe
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Voici le détail [1] complémentaire.' ]]]])),
        ]);
        $service = new ChatResearchService(
            new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $keyValues,
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
        );

        $result = $service->run($history[3]);

        // Aucun appel SearXNG ni extraction : planification + synthèse uniquement.
        self::assertCount(2, $requests);
        self::assertStringNotContainsString('/search', implode(' ', array_column($requests, 'url')));
        self::assertStringNotContainsString('/extract', implode(' ', array_column($requests, 'url')));

        // Planification de relance : profil avec raisonnement léger.
        $planBody = json_decode((string) $requests[0]['options']['body'], true);
        self::assertSame('fast_low', $planBody['level']);

        // Synthèse directe : prompt sans citations, message sans extraits,
        // limite « followup » et citations résiduelles retirées du contenu.
        $synthesisBody = json_decode((string) $requests[1]['options']['body'], true);
        self::assertSame('standard', $synthesisBody['level']);
        self::assertStringContainsString('aucune recherche web', $synthesisBody['messages'][0]['content']);
        self::assertStringNotContainsString('Cite les sources', $synthesisBody['messages'][0]['content'], 'Prompt direct : pas de règle de citation.');
        $last = $synthesisBody['messages'][count($synthesisBody['messages']) - 1];
        self::assertStringContainsString(
            'LONGUEUR DE RÉPONSE IMPÉRATIVE : '.sprintf('Réponds directement en %d mots maximum', 300),
            $last['content'],
            'Relance sans recherche => limite « followup » en fin de message user.',
        );
        self::assertStringNotContainsString('SOURCES ET EXTRAITS', $last['content']);
        self::assertStringContainsString('Peux-tu approfondir ?', $last['content']);

        self::assertSame('Voici le détail  complémentaire.', $result['content'], 'Citations [n] retirées d’une réponse sans sources.');
        self::assertSame([], $result['sources']);
    }

    public function testFollowupPlanningFailureFallsBackToRawQuestionSearch(): void
    {
        $conversation = (new ChatConversation()->setUser(new DashboardUser('fallback-user')));
        $history = [
            $this->message($conversation, ChatMessageRole::User, 'Question initiale ?', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, 'Première réponse.', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::User, 'Peux-tu approfondir ?', ChatMessageStatus::Done),
            $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running),
        ];

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn($history);
        $keyValues = $this->keyValues();

        $requests = [];
        $http = $this->httpMock($requests, [
            // Planification en échec (ex. profil fast_low pas encore déployé)
            new MockResponse('{"detail": "Niveau inconnu."}', ['http_code' => 400]),
            // Recherche avec la question brute (repli)
            new MockResponse(json_encode(['results' => []])),
            // Synthèse
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'OK.']]]])),
        ]);
        $service = new ChatResearchService(
            new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $keyValues,
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
        );

        $result = $service->run($history[3]);

        // Repli : la recherche a lieu avec la question brute.
        $searches = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/search')));
        self::assertCount(1, $searches);
        parse_str((string) parse_url($searches[0]['url'], PHP_URL_QUERY), $qs);
        self::assertSame('Peux-tu approfondir ?', $qs['q']);
        // Aucune recherche => sources vides : la synthèse est « directe » mais
        // la génération ne doit pas échouer.
        self::assertSame('OK.', $result['content']);
        self::assertSame([], $result['sources']);
    }

    /**
     * Requêtes shopping de la planification : routées vers le métamoteur et la
     * catégorie SearXNG « shopping », produits en tête des sources citées.
     */
    public function testShoppingQueriesRouteToMetasearchAndSearxngCategory(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('researcher'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'Trouve-moi un mini PC AMD Ryzen AI à bon prix', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);

        $requests = [];
        $http = $this->httpMock($requests, [
            // 1. planification : requête web + requête shopping
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["mini pc amd ryzen ai avis"], "shopping": ["mini PC AMD Ryzen AI"]}']]]])),
            // 2. métamoteur shopping (première requête produit)
            new MockResponse(json_encode([
                'results' => [
                    ['site' => 'amazon.fr', 'title' => 'Mini PC Ryzen AI 9 HX 370', 'price' => 799.0, 'priceText' => '799,00 €', 'url' => 'https://www.amazon.fr/dp/B1'],
                ],
                'sites' => [
                    ['site' => 'amazon.fr', 'ok' => true, 'count' => 1],
                    ['site' => 'cdiscount.com', 'ok' => false, 'count' => 0, 'error' => 'bloqué'],
                ],
            ])),
            // 3. catégorie SearXNG « shopping »
            new MockResponse(json_encode(['results' => [
                ['title' => 'Mini PC AliExpress', 'url' => 'https://fr.aliexpress.com/item/1.html', 'content' => '742,45€'],
            ]])),
            // 4. recherche web (question originale préfixée + variante LLM)
            new MockResponse(json_encode(['results' => [
                ['title' => 'Comparatif mini PC', 'url' => 'https://tech.example/comparatif', 'content' => 'Les meilleurs mini PC…', 'engine' => 'duckduckgo'],
            ]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Avis Ryzen AI', 'url' => 'https://tech.example/avis', 'content' => 'Le NPU…', 'engine' => 'duckduckgo'],
            ]])),
            // 5. extraction plein texte (sources web uniquement)
            new MockResponse(json_encode(['extracts' => []])),
            // 6. synthèse
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Réponse produits [1][3]']]]])),
        ]);
        $service = new ChatResearchService(
            new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $this->keyValues(),
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($this->keyValues()),
            new ChatProgressStats($this->keyValues()),
        );

        $result = $service->run($assistantMessage);

        // Le métamoteur a bien été appelé avec la requête produit et les sites.
        $shoppingCalls = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/shopping')));
        self::assertCount(1, $shoppingCalls);
        parse_str((string) parse_url($shoppingCalls[0]['url'], PHP_URL_QUERY), $qs);
        self::assertSame('mini PC AMD Ryzen AI', $qs['q']);
        self::assertSame('amazon.fr,cdiscount.com', $qs['sites']);
        // La catégorie shopping SearXNG a été interrogée.
        $categoryCalls = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], 'categories=shopping')));
        self::assertCount(1, $categoryCalls);
        // Produits shopping en tête des sources, prix présent dans le contenu.
        $sources = $result['sources'];
        self::assertSame('https://www.amazon.fr/dp/B1', $sources[0]['url']);
        self::assertSame('https://fr.aliexpress.com/item/1.html', $sources[1]['url']);
        $urls = array_column($sources, 'url');
        self::assertContains('https://tech.example/comparatif', $urls, 'Les sources web générales complètent les produits.');
    }

    /** Recherche shopping désactivée pour le niveau : aucune couche shopping interrogée. */
    public function testShoppingDisabledPerLevelSkipsShoppingLayers(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('researcher'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'Trouve-moi un mini PC à bon prix', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage, $assistantMessage]);

        $requests = [];
        $http = $this->httpMock($requests, [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": ["mini pc comparatif"], "shopping": ["mini PC AMD Ryzen AI"]}']]]])),
            new MockResponse(json_encode(['results' => [
                ['title' => 'Comparatif mini PC', 'url' => 'https://tech.example/comparatif', 'content' => '…', 'engine' => 'duckduckgo'],
            ]])),
            new MockResponse(json_encode(['results' => []])),
            new MockResponse(json_encode(['extracts' => []])),
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'OK [1]']]]])),
        ]);
        $service = new ChatResearchService(
            new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $this->keyValues(['ChatShoppingLevels' => ['local' => false, 'standard' => false, 'deep' => true, 'research' => true, 'assistant' => true]]),
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($this->keyValues()),
            new ChatProgressStats($this->keyValues()),
        );

        $result = $service->run($assistantMessage);

        self::assertNotEmpty($result['sources'], 'La recherche web générale reste active.');
        $shoppingCalls = array_filter($requests, static fn ($r) => str_contains($r['url'], '/shopping') || str_contains($r['url'], 'categories=shopping'));
        self::assertCount(0, $shoppingCalls, 'Niveau sans shopping : ni métamoteur ni catégorie shopping interrogés.');
    }

    /** Activation par niveau : lecture et sauvegarde du toggle admin. */
    public function testShoppingLevelsRoundTrip(): void
    {
        $store = [];
        $keyValues = $this->createMock(KeyValueRepository::class);
        $keyValues->method('getValue')->willReturnCallback(static function (KeyValueKey $key) use (&$store): mixed {
            return $store[$key->name] ?? null;
        });
        $keyValues->method('setValue')->willReturnCallback(static function (KeyValueKey $key, mixed $value) use (&$store): void {
            $store[$key->name] = $value;
        });
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $service = new ChatResearchService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $keyValues,
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
        );

        // Défaut : actif pour les niveaux sélectionnables.
        self::assertTrue($service->shoppingEnabled(ChatMessageLevel::Local));
        self::assertTrue($service->shoppingEnabled(ChatMessageLevel::Assistant));
        self::assertSame(['local' => true, 'assistant' => true], $service->shoppingLevels());

        $service->saveShoppingLevels(false, true);
        self::assertFalse($service->shoppingEnabled(ChatMessageLevel::Local));
        self::assertTrue($service->shoppingEnabled(ChatMessageLevel::Assistant));
        self::assertSame(['local' => false, 'assistant' => true], $service->shoppingLevels());

        // Clés historiques conservées si elles existaient déjà (rejeu).
        self::assertSame(['local' => false, 'assistant' => true], $store['ChatShoppingLevels']);
        $service->saveShoppingLevels(true, false);
        self::assertTrue($service->shoppingEnabled(ChatMessageLevel::Local));
        self::assertFalse($service->shoppingEnabled(ChatMessageLevel::Assistant));
    }

    /* ----- Méta-moteurs : ils occupent des slots du quota du niveau ----- */

    /** Registry de test : un moteur par entrée, dans l'ordre de la liste. */
    private function metaRegistry(array $engines): ChatMetaEngineRegistry
    {
        return new ChatMetaEngineRegistry($engines, $this->keyValues());
    }

    /**
     * Faux moteur : rend les sources fournies ou lève l'exception fournie.
     *
     * @param array<int, array{title: string, url: string, content: string}> $sources
     */
    private function fauxMoteur(string $id, array $sources = [], ?\Throwable $exception = null): FauxMetaMoteur
    {
        return new FauxMetaMoteur($id, $sources, $exception);
    }

    /**
     * Sources d'un faux moteur, URLs distinctes par moteur.
     *
     * @return array<int, array{title: string, url: string, content: string}>
     */
    private function sourcesFictives(string $prefixe, int $nombre): array
    {
        $sources = [];
        for ($i = 1; $i <= $nombre; ++$i) {
            $sources[] = [
                'title' => 'Méta '.$prefixe.' '.$i,
                'url' => sprintf('https://%s%d.example/page', $prefixe, $i),
                'content' => 'Extrait '.$prefixe.' '.$i,
            ];
        }

        return $sources;
    }

    /** Niveau standard, question initiale avec une variante LLM : 2 requêtes web planifiées. */
    private function scenarioStandard(): array
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('meta-user'));
        // Niveau explicite standard : ce scénario vérifie le pipeline hérité
        // (ChatResearchService n'est plus choisi que par un ancien message).
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running)
            ->setLevel(ChatMessageLevel::Standard);
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([
            $this->message($conversation, ChatMessageRole::User, 'Quels sont les meilleurs isolants pour des combles ?', ChatMessageStatus::Done),
            $assistantMessage,
        ]);

        return [$assistantMessage, $messagesRepo];
    }

    private function runMetaScenario(?ChatMetaEngineRegistry $registry, array &$requests, int $generalSearches = 0, bool $withMeta = true): array
    {
        [$assistantMessage, $messagesRepo] = $this->scenarioStandard();
        $keyValues = $this->keyValues();
        // Nombre d'appels de recherche générale attendus : deux requêtes sont
        // planifiées, mais des sources méta peuvent en absorber une partie en
        // occupant des slots du quota.
        if ($generalSearches <= 0) {
            $generalSearches = $registry === null || !$withMeta ? 2 : 1;
        }
        // Planification : question originale (toujours en 1re) + une variante ;
        // le LLM choisit lui-même les outils et leur part des 5 slots — sans clé
        // "meta" dans sa réponse, aucun moteur n'est interrogé.
        $plan = ['queries' => ['variante isolants']];
        if ($withMeta) {
            $plan['meta'] = [
                'wiki' => ['query' => 'isolants biosourcés', 'slots' => 2],
                'govfr' => ['query' => 'réglementation combles France', 'slots' => 1],
                'reddit' => ['query' => 'retours utilisateurs isolants', 'slots' => 1],
                'searxng' => ['slots' => 1],
            ];
        }
        $responses = [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => json_encode($plan)]]]])),
        ];
        $searchResponses = [
            // Recherche générale de la question originale (domaines ni wikipedia
            // ni reddit : les sources méta ne sont donc pas déclassées par le tri).
            new MockResponse(json_encode(['results' => [
                ['title' => 'Blog — isolants', 'url' => 'https://blog.example/isolants', 'content' => '…', 'engine' => 'duckduckgo'],
                ['title' => 'Actu — combles', 'url' => 'https://actu.example/combles', 'content' => '…', 'engine' => 'duckduckgo'],
            ]])),
            // Recherche de la variante LLM.
            new MockResponse(json_encode(['results' => [
                ['title' => 'Forum — variante', 'url' => 'https://forum.example/isolants', 'content' => '…', 'engine' => 'duckduckgo'],
            ]])),
        ];
        for ($i = 0; $i < $generalSearches; ++$i) {
            $responses[] = $searchResponses[$i];
        }
        $responses[] = new MockResponse(json_encode(['extracts' => []]));
        $responses[] = new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Synthèse [1].']]]]));

        $service = new ChatResearchService(
            new ChatMiddlewareClient($this->httpMock($requests, $responses), 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $keyValues,
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
            $registry,
        );

        return $service->run($assistantMessage);
    }

    /**
     * Service seul (sans conversation) : pour les méthodes publiques qui
     * travaillent sur une planification déjà obtenue (searchWeb, metaSelection).
     */
    private function researchService(MockHttpClient $http, ?ChatMetaEngineRegistry $registry = null): ChatResearchService
    {
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $keyValues = $this->keyValues();

        return new ChatResearchService(
            new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $keyValues,
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
            $registry,
        );
    }

    /** Mode local : cinq sources au maximum, quels que soient les résultats du moteur. */
    public function testLocalModeCapsSourcesAtFive(): void
    {
        $requests = [];
        $http = $this->httpMock($requests, [
            new MockResponse(json_encode(['results' => $this->sourcesFictives('web', 12)])),
        ]);

        $sources = $this->researchService($http)->searchWeb(['mini PC AMD'], ChatMessageLevel::Local);

        self::assertCount(5, $sources, '12 résultats pour une requête : le quota local en retient 5.');
        self::assertSame(range(1, 5), array_column($sources, 'id'), 'Les identifiants restent 1..5.');
    }

    /**
     * Répartition des slots : la part attribuée à « searxng » borne la recherche
     * générale, celle des moteurs borne leurs propres sources.
     */
    public function testMetaSelectionSlotsBoundEveryTool(): void
    {
        $wiki = $this->fauxMoteur('wiki', $this->sourcesFictives('wiki', 3));
        $reddit = $this->fauxMoteur('reddit', $this->sourcesFictives('reddit', 3));
        $requests = [];
        $http = $this->httpMock($requests, [
            new MockResponse(json_encode(['results' => $this->sourcesFictives('web', 6)])),
        ]);
        $service = $this->researchService($http, $this->metaRegistry([$wiki, $reddit]));

        // Forme demandée par les prompts : {outil: {query, slots}}.
        $selection = $service->metaSelection([
            'wiki' => ['query' => 'isolants biosourcés', 'slots' => 2],
            'reddit' => ['query' => 'retours isolants', 'slots' => 2],
            'searxng' => ['slots' => 1],
        ], ChatMessageLevel::Local, ['isolants combles']);

        self::assertSame(['wiki' => 2, 'reddit' => 2, 'searxng' => 1], array_map(
            static fn (array $tool): int => $tool['slots'],
            $selection,
        ));

        $sources = $service->searchWeb(['isolants combles'], ChatMessageLevel::Local, [], $selection);

        // 2 + 2 sources spécialisées + 1 slot resté à la recherche générale.
        self::assertCount(5, $sources);
        self::assertSame(
            ['https://wiki1.example/page', 'https://reddit1.example/page', 'https://wiki2.example/page', 'https://reddit2.example/page'],
            array_column(array_slice($sources, 0, 4), 'url'),
            'Un tour par moteur, chacun borné à son nombre de slots.',
        );
        self::assertStringContainsString('web', $sources[4]['url'], 'Dernier slot : recherche web générale.');
        self::assertSame(
            1,
            count(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search'))),
            'Un seul slot web : une seule requête générale.',
        );
    }

    /** Un outil peut demander plusieurs slots à lui seul (les autres n'ont plus rien). */
    public function testASingleToolCanTakeAllButOneSlot(): void
    {
        $wiki = $this->fauxMoteur('wiki', $this->sourcesFictives('wiki', 5));
        $requests = [];
        $http = $this->httpMock($requests, [
            new MockResponse(json_encode(['results' => $this->sourcesFictives('web', 2)])),
        ]);
        $service = $this->researchService($http, $this->metaRegistry([$wiki]));

        // Sans part explicite pour la recherche générale, un slot lui reste
        // réservé : le moteur est plafonné à 4 des 5 sources du mode local.
        $selection = $service->metaSelection(['wiki' => ['query' => 'isolants', 'slots' => 9]], ChatMessageLevel::Local, ['isolants']);

        $sources = $service->searchWeb(['isolants'], ChatMessageLevel::Local, [], $selection);

        self::assertCount(5, $sources);
        self::assertCount(4, array_filter($sources, static fn (array $s): bool => str_contains($s['url'], 'wiki')));
    }

    public function testMetaEnginesTakeSlotsFromTheLevelQuota(): void
    {
        // Trois outils qui répondent et un slot réservé à la recherche
        // générale : 2 + 1 + 1 sources spécialisées, puis 1 source web.
        $engines = [
            $this->fauxMoteur('wiki', $this->sourcesFictives('wiki', 2)),
            $this->fauxMoteur('govfr', $this->sourcesFictives('govfr', 2)),
            $this->fauxMoteur('reddit', $this->sourcesFictives('reddit', 2)),
        ];
        $expectedUrls = [
            'https://wiki1.example/page',
            'https://govfr1.example/page',
            'https://reddit1.example/page',
            'https://wiki2.example/page',
        ];

        // Sans méta-moteurs : 2 requêtes web planifiées => 2 appels GET /search.
        $requestsBase = [];
        $this->runMetaScenario(null, $requestsBase);
        $searchesBase = array_values(array_filter($requestsBase, static fn ($r) => str_contains($r['url'], '/search')));
        self::assertCount(2, $searchesBase, 'Référence : chaque requête planifiée déclenche une recherche générale.');

        $requestsMeta = [];
        $result = $this->runMetaScenario($this->metaRegistry($engines), $requestsMeta);

        $searchesMeta = array_values(array_filter($requestsMeta, static fn ($r) => str_contains($r['url'], '/search')));
        self::assertCount(1, $searchesMeta, 'Les sources méta occupent des slots : la 2e requête générale n’a pas lieu.');

        // Les sources méta remontent en tête, identifiants [1..n].
        self::assertSame($expectedUrls, array_column(array_slice($result['sources'], 0, 4), 'url'));
        self::assertSame([1, 2, 3, 4], array_column(array_slice($result['sources'], 0, 4), 'id'));
        self::assertCount(5, $result['sources'], 'Le quota standard (5) est rempli : 4 méta + 1 générale.');
    }

    public function testMetaEnginesDoNotAddLlmCalls(): void
    {
        $requests = [];
        // Une seule source méta : les deux recherches générales ont bien lieu.
        $this->runMetaScenario(
            $this->metaRegistry([$this->fauxMoteur('wiki', $this->sourcesFictives('wiki', 1))]),
            $requests,
            2,
        );

        $llmCalls = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/v1/chat/completions')));
        self::assertCount(2, $llmCalls, 'Méta-moteurs actifs : toujours planification + synthèse, aucun appel LLM supplémentaire.');
    }

    public function testMetaEngineFailureKeepsGeneralSearch(): void
    {
        $requests = [];
        $result = $this->runMetaScenario(
            $this->metaRegistry([$this->fauxMoteur('en-panne', [], new \RuntimeException('moteur indisponible'))]),
            $requests,
            2,
        );

        // Aucune exception propagée : les sources générales complètes sont là.
        $urls = array_column($result['sources'], 'url');
        self::assertContains('https://blog.example/isolants', $urls);
        self::assertContains('https://actu.example/combles', $urls);
        self::assertContains('https://forum.example/isolants', $urls);
        self::assertNotContains('https://meta.example/page', $urls);
        self::assertSame('Synthèse [1].', $result['content']);
        $searches = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/search')));
        self::assertCount(2, $searches, 'Moteur en échec : les deux recherches générales planifiées ont lieu.');
    }

    /** Planification sans clé "meta" : aucun méta-moteur n'est lancé, rien n'est automatique. */
    public function testPlanningWithoutMetaKeyRunsNoMetaEngine(): void
    {
        $wiki = $this->fauxMoteur('wiki', $this->sourcesFictives('wiki', 2));
        $requests = [];
        $result = $this->runMetaScenario($this->metaRegistry([$wiki]), $requests, withMeta: false);

        // Rien n'est lancé automatiquement : pas de moteur interrogé.
        self::assertSame(0, $wiki->nbAppels, 'Sans clé "meta" dans la planification, aucun moteur n’est interrogé.');
        // Les recherches générales ont bien lieu (les 2 requêtes planifiées).
        $searches = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/search')));
        self::assertCount(2, $searches, 'Les 2 requêtes web planifiées déclenchent 2 recherches générales.');
        self::assertNotContains('https://wiki1.example/page', array_column($result['sources'], 'url'), 'Aucune source méta dans les résultats.');
    }

    /** La requête dédiée du LLM est bien celle transmise au moteur sélectionné. */
    public function testPlanningWithMetaKeySendsDedicatedQueryToTheEngine(): void
    {
        $wiki = new FauxMetaMoteur('wiki', $this->sourcesFictives('wiki', 1));
        $requests = [];
        // Une seule source méta : les deux requêtes planifiées passent donc en
        // recherche générale (5 slots du niveau standard non remplis).
        $this->runMetaScenario($this->metaRegistry([$wiki]), $requests, 2);

        self::assertSame(1, $wiki->nbAppels, 'Le moteur sélectionné dans "meta" est interrogé une fois.');
        self::assertSame('isolants biosourcés', $wiki->derniereRequete, 'Le moteur reçoit la requête dédiée de la planification.');
    }

    /* ----- Contrat de planification : décisions et replis ----- */

    /**
     * Première question d'une conversation (aucune réponse assistant
     * antérieure) : la planification seule est lancée, les réponses suivantes
     * (ex. une recherche) restent disponibles dans le même MockHttpClient.
     * Le niveau du message est Standard : la planification passe par le profil
     * interne « fast », cohérent avec ce fixture.
     *
     * @return array{0: array{web: array, shopping: array, meta: array, decision: string}, 1: ChatResearchService, 2: ChatConversation}
     */
    private function planFirstQuestion(string $question, string $planJson, array &$requests, ?ChatMetaEngineRegistry $registry = null, array $extraResponses = []): array
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('plan-user'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, $question, ChatMessageStatus::Done);
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$userMessage]);
        $keyValues = $this->keyValues();
        $responses = [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => $planJson]]]])),
            ...$extraResponses,
        ];
        $http = $this->httpMock($requests, $responses);
        $service = new ChatResearchService(
            new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $keyValues,
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
            $registry,
        );

        return [$service->planQueries($question, ChatMessageLevel::Standard, $conversation), $service, $conversation];
    }

    /** Première question, plan vide : décision « no_search », aucune recherche. */
    public function testFirstQuestionWithEmptyPlanDecidesNoSearch(): void
    {
        $requests = [];
        [$plan] = $this->planFirstQuestion('Résume-moi notre discussion de ce matin', '{"queries": [], "shopping": [], "meta": {}}', $requests);

        // « no_search » est une décision du modèle, y compris sur la première
        // question d'une conversation : aucun repli sur la question brute.
        self::assertSame(ChatResearchService::DECISION_NO_SEARCH, $plan['decision']);
        self::assertSame([], $plan['web']);
        self::assertSame([], $plan['shopping']);
        self::assertSame([], $plan['meta']);
        self::assertCount(0, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')), 'Aucune recherche web déclenchée par un plan vide.');
        // Fixture cohérent : la planification passe par le profil interne « fast ».
        $planBody = json_decode((string) $requests[0]['options']['body'], true);
        self::assertSame('fast', $planBody['level']);
    }

    /** Première question, JSON de plan invalide : repli question brute + recherche. */
    public function testFirstQuestionWithInvalidPlanJsonFallsBackToRawQuestionAndSearches(): void
    {
        $question = 'Quels sont les meilleurs isolants pour des combles en 2026 ?';
        $requests = [];
        [$plan, $service] = $this->planFirstQuestion($question, '{"queries": [', $requests, extraResponses: [
            new MockResponse(json_encode(['results' => [
                ['title' => 'Isolants biosourcés', 'url' => 'https://isolants.example/page', 'content' => 'Extrait', 'engine' => 'duckduckgo'],
            ]])),
        ]);

        // Sortie inexploitable : décision dédiée, mais la recherche est conservée.
        self::assertSame(ChatResearchService::DECISION_INVALID, $plan['decision']);
        self::assertSame([$question], $plan['web']);

        $service->searchWeb($plan['web'], ChatMessageLevel::Standard);
        $searches = array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        self::assertCount(1, $searches, 'La recherche de repli a bien lieu.');
        parse_str((string) parse_url($searches[0]['url'], PHP_URL_QUERY), $qs);
        self::assertSame($question, $qs['q'], 'La question brute est recherchée telle quelle.');
    }

    /** « queries » d'un mauvais type : sortie inexploitable, repli question brute. */
    public function testPlanWithWrongQueriesTypeIsInvalidGeneratorOutput(): void
    {
        $requests = [];
        [$plan] = $this->planFirstQuestion('Capitale de la France ?', '{"queries": "pas une liste"}', $requests);

        self::assertSame(ChatResearchService::DECISION_INVALID, $plan['decision']);
        self::assertSame(['Capitale de la France ?'], $plan['web']);
        self::assertSame([], $plan['shopping']);
        self::assertSame([], $plan['meta']);
    }

    /** Requêtes web vides ou blanches : filtrées, décision « no_search ». */
    public function testPlanWithEmptyQueryStringsDecidesNoSearch(): void
    {
        $requests = [];
        [$plan] = $this->planFirstQuestion('Capitale de la France ?', '{"queries": ["", "  "]}', $requests);

        self::assertSame(ChatResearchService::DECISION_NO_SEARCH, $plan['decision']);
        self::assertSame([], $plan['web']);
    }

    /** Requête produit sans requête web : décision « shopping_search ». */
    public function testPlanWithShoppingQueriesDecidesShoppingSearch(): void
    {
        $requests = [];
        [$plan] = $this->planFirstQuestion('Un bon poêle à granulés pour 80 m² ?', '{"queries": [], "shopping": ["poêle à granulés"]}', $requests);

        self::assertSame(ChatResearchService::DECISION_SHOPPING_SEARCH, $plan['decision']);
        // Première question : la couche shopping ne dispense pas de la recherche
        // générale de la question brute.
        self::assertSame(['Un bon poêle à granulés pour 80 m² ?'], $plan['web']);
        self::assertSame(['poêle à granulés'], $plan['shopping']);
    }

    /** Requêtes web planifiées : décision « general_search », question en tête. */
    public function testPlanWithWebQueriesDecidesGeneralSearch(): void
    {
        $requests = [];
        [$plan] = $this->planFirstQuestion('Quelle météo à Strasbourg ce week-end ?', '{"queries": ["météo Strasbourg"]}', $requests);

        self::assertSame(ChatResearchService::DECISION_GENERAL_SEARCH, $plan['decision']);
        // Première question : la question brute est recherchée en premier, la
        // variante du L complète sans la remplacer.
        self::assertSame(['Quelle météo à Strasbourg ce week-end ?', 'météo Strasbourg'], $plan['web']);
        self::assertSame([], $plan['shopping']);
    }

    /** Outil spécialisé avec requête dédiée : décision « specialized_search ». */
    public function testPlanWithMetaToolDedicatedQueryDecidesSpecializedSearch(): void
    {
        $wiki = $this->fauxMoteur('wikipedia', $this->sourcesFictives('wiki', 1));
        $requests = [];
        [$plan] = $this->planFirstQuestion(
            'Histoire du poêle à granulés',
            '{"queries": [], "meta": {"wikipedia": {"query": "poêle à granulés", "slots": 1}}}',
            $requests,
            $this->metaRegistry([$wiki]),
        );

        self::assertSame(ChatResearchService::DECISION_SPECIALIZED_SEARCH, $plan['decision']);
        self::assertSame([], $plan['web']);
        self::assertSame(['wikipedia' => ['query' => 'poêle à granulés', 'slots' => 1]], $plan['meta']);
    }

    /** Outil spécialisé sans requête dédiée (forme « slots » seule) : rien n'est lancé. */
    public function testPlanWithMetaToolWithoutDedicatedQueryDecidesNoSearch(): void
    {
        $wiki = $this->fauxMoteur('wikipedia', $this->sourcesFictives('wiki', 1));
        $requests = [];
        [$plan] = $this->planFirstQuestion(
            'Histoire du poêle à granulés',
            '{"queries": [], "meta": {"wikipedia": 1}}',
            $requests,
            $this->metaRegistry([$wiki]),
        );

        // Sans requête dédiée, un outil spécialisé n'a pas de repli possible :
        // il est écarté et la décision reste « no_search ».
        self::assertSame(ChatResearchService::DECISION_NO_SEARCH, $plan['decision']);
        self::assertSame([], $plan['meta']);
        self::assertSame(0, $wiki->nbAppels, 'Aucun moteur n’est interrogé par la planification.');
    }

    /**
     * Règles de périmètre des prompts de planification : décomposition des
     * demandes comparatives/techniques en dimensions documentables et
     * conservation des contraintes chiffrées (ex. « de 4 à 8 kW ») ; sur une
     * relance, le doute ne déclenche plus de recherche par défaut et la
     * répétition d'une recherche déjà faite est interdite.
     */
    public function testPlanificationDecomposeEtConserveLePerimetreChiffre(): void
    {
        // Cas 1 : première question — prompt de planification initial.
        $requests = [];
        [$plan] = $this->planFirstQuestion(
            'Comparatif des pompes à chaleur de 4 à 8 kW',
            '{"queries": ["a"]}',
            $requests,
        );
        $planBody = json_decode((string) $requests[0]['options']['body'], true);
        $planSystem = $planBody['messages'][0]['content'];
        self::assertSame(ChatResearchService::DECISION_GENERAL_SEARCH, $plan['decision'], 'Une requête planifiée : recherche générale.');
        self::assertStringContainsString('décompose-la en dimensions', $planSystem, 'Les demandes comparatives sont décomposées en dimensions documentables.');
        self::assertStringContainsString('Conserve les contraintes chiffrées', $planSystem, 'Les contraintes chiffrées sont conservées dans les requêtes.');
        self::assertStringContainsString('de 4 à 8 kW', $planSystem, 'L\'exemple de plage chiffrée figure dans le prompt.');

        // Cas 2 : relance — le prompt followup décide selon le besoin réel
        // d'information externe, sans recherche par défaut dans le doute.
        $conversation = (new ChatConversation())->setUser(new DashboardUser('plan-followup'));
        $q1 = $this->message($conversation, ChatMessageRole::User, 'Première question de recherche', ChatMessageStatus::Done);
        $r1 = $this->message($conversation, ChatMessageRole::Assistant, 'Réponse précédente.', ChatMessageStatus::Done);
        $q2 = $this->message($conversation, ChatMessageRole::User, 'Question de suivi', ChatMessageStatus::Done);
        $pending = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn([$q1, $r1, $q2, $pending]);
        $keyValues = $this->keyValues();

        $followupRequests = [];
        $responses = [
            new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": []}']]]])),
        ];
        $http = $this->httpMock($followupRequests, $responses);
        $service = new ChatResearchService(
            new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'),
            $messagesRepo,
            $keyValues,
            $this->contextBuilder($messagesRepo),
            new ChatReplyTokensStats($keyValues),
            new ChatProgressStats($keyValues),
        );

        $followupPlan = $service->planQueries('Question de suivi', ChatMessageLevel::Standard, $conversation);

        $followupBody = json_decode((string) $followupRequests[0]['options']['body'], true);
        $followupSystem = $followupBody['messages'][0]['content'];
        self::assertSame(ChatResearchService::DECISION_NO_SEARCH, $followupPlan['decision'], 'Une liste vide de requêtes est une décision « no_search ».');
        self::assertStringContainsString("Décide selon le besoin réel d'information externe", $followupSystem, 'La règle de décision réelle a remplacé l\'ancien « dans le doute ».');
        self::assertStringContainsString('Le doute ne provoque pas une recherche par défaut', $followupSystem);
        self::assertStringContainsString('Ne répète pas une recherche déjà faite', $followupSystem, 'L\'anti-répétition des requêtes déjà faites est présent.');
        self::assertStringNotContainsString(
            "Dans le doute, produis des requêtes plutôt qu'une liste vide",
            $followupSystem,
            'L\'ancienne règle « dans le doute, cherche » a été supprimée.',
        );
    }
}

/**
 * Moteur double des tests du pipeline : rend les sources configurées ou lève
 * l'exception fournie (ChatMetaEngineRegistry ignore un moteur en échec).
 */
final class FauxMetaMoteur implements ChatMetaEngineInterface
{
    public int $nbAppels = 0;

    /** Dernière requête reçue (trim déjà appliqué par le registry). */
    public string $derniereRequete = '';

    /**
     * @param array<int, array{title: string, url: string, content: string}> $sources
     */
    public function __construct(
        private readonly string $identifiant,
        private readonly array $sources = [],
        private readonly ?\Throwable $exception = null,
    ) {
    }

    public function id(): string
    {
        return $this->identifiant;
    }

    public function label(): string
    {
        return 'Faux moteur '.$this->identifiant;
    }

    public function description(): string
    {
        return 'Domaine de test du faux moteur '.$this->identifiant;
    }

    public function harvest(string $query, ChatMessageLevel $level, array $priorityEngines): array
    {
        ++$this->nbAppels;
        $this->derniereRequete = $query;
        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $this->sources;
    }
}
