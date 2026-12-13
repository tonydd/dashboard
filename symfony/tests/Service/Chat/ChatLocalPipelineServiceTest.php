<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\ChatUserProfile;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageLevel;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Enum\KeyValueKey;
use App\Exception\ChatMiddlewareException;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatContextBuilder;
use App\Service\Chat\ChatLocalPipelineService;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\ChatProgressStats;
use App\Service\Chat\ChatReplyTokensStats;
use App\Service\Chat\ChatResearchService;
use App\Service\Chat\MetaEngine\ChatMetaEngineRegistry;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatLocalPipelineServiceTest extends TestCase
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

    /** Réponses middleware mockées dans l'ordre, en enregistrant les requêtes. */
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
            ->setLevel(ChatMessageLevel::Local)
            ->setStatus($status);
    }

    private function contextBuilder(ChatMessageRepository $messagesRepo, ?ChatUserProfileRepository $profiles = null, ?ChatMessageRepository $memoryRepo = null): ChatContextBuilder
    {
        $memoryService = new ChatMemoryService(
            $this->createMock(EntityManagerInterface::class),
            $memoryRepo ?? $this->createMock(ChatMessageRepository::class),
            $profiles ?? $this->createMock(ChatUserProfileRepository::class),
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new NullLogger(),
        );

        return new ChatContextBuilder($messagesRepo, $memoryService);
    }

    /* ----- Réponse directe (aucune recherche nécessaire) et sections personnelles ----- */

    /**
     * Premier plan sans aucune recherche (ni web, ni shopping, ni méta) : le
     * pipeline court-circuite la boucle, streame une synthèse directe avec la
     * variante « aucune recherche web n'a été faite », et n'émet que
     * « planning » puis « synthesis » — aucun /search, aucun /extract.
     */
    public function testFirstQuestionWithoutResearchNeededAnswersDirectly(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn((new ChatUserProfile($conversation->getUser()))->setProfile('Habite à Lyon.'));
        $memoryRepo = $this->createMock(ChatMessageRepository::class);
        $memoryRepo->method('searchKeywords')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)
                ->setStatus(ChatMessageStatus::Done)->setContent('x')
                ->setSummary('La chaudière a été entretenue en octobre.')->setKeywords(['chaudière']),
        ]);

        $requests = [];
        $responses = [
            // 1. planification : aucune requête, aucun outil
            $this->chatResponse('{"queries": [], "shopping": [], "meta": {}}'),
            // 2. synthèse directe streamée
            $this->streamResponse(['Bonjour ! Que puis-je faire pour toi ?']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $this->keyValues(), null, $profiles, $memoryRepo);

        $events = [];
        $result = $service->runWithEvents($assistantMessage, static function (string $event, array $payload) use (&$events): void {
            $events[] = [$event, $payload];
        });

        self::assertSame('Bonjour ! Que puis-je faire pour toi ?', $result['content']);
        self::assertSame([], $result['sources'], 'Aucune source : la réponse est directe.');
        self::assertCount(0, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')), 'Décision « no_search » : aucun appel /search.');
        self::assertCount(0, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/extract')), 'Décision « no_search » : aucun appel /extract.');

        // Étapes émises : planification puis synthèse directe, rien d'autre.
        $stages = array_values(array_map(
            static fn (array $e): string => (string) ($e[1]['stage'] ?? ''),
            array_filter($events, static fn (array $e): bool => $e[0] === 'stage'),
        ));
        self::assertSame(['planning', 'synthesis'], $stages, 'Aucun tour de recherche ni évaluation émis.');

        // Le prompt de synthèse est la variante directe : il annonce qu'aucune
        // recherche web n'a été faite, sans section sources ni mémoire.
        $chatCalls = array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions')));
        self::assertCount(2, $chatCalls, 'Exactement deux appels LLM : planification + synthèse.');
        $synthesisBody = json_decode((string) $chatCalls[1]['options']['body'], true);
        self::assertStringContainsString("aucune recherche web n'a été faite", $synthesisBody['messages'][0]['content'], 'Le system prompt est la variante directe.');
        self::assertCount(2, $synthesisBody['messages'], 'System + question courante seule, sans historique ni mémoire.');
    }

    /**
     * Instrumentation : une génération journalise exactement une ligne de trace,
     * avec la décision de recherche, les compteurs d'appels et les volumes de
     * contexte — jamais la question ni le contenu du profil (données
     * personnelles).
     */
    public function testPipelineLogsOneTraceLineWithDecisionAndContextVolumes(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn((new ChatUserProfile($conversation->getUser()))->setProfile('Habite à Lyon avec une chaudière à granulés.'));

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": [], "shopping": [], "meta": {}}'),
            $this->streamResponse(['ok']),
        ];
        $traces = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message, array $context = []) use (&$traces): void {
            $traces[] = ['message' => $message, 'context' => $context];
        });

        $service = $this->service($this->httpMock($requests, $responses), $messagesRepo, $this->keyValues(), null, $profiles, null, $logger);
        $service->runWithEvents($assistantMessage, static function (): void {});

        self::assertCount(1, $traces, 'Une seule ligne de trace par génération.');
        self::assertSame('Chat local : pipeline terminé', $traces[0]['message']);
        $context = $traces[0]['context'];
        self::assertSame(ChatResearchService::DECISION_NO_SEARCH, $context['research_decision'], 'La décision de recherche est tracée.');
        self::assertSame(0, $context['search_turns'], 'Aucun tour de recherche.');
        self::assertSame(0, $context['assessment_calls'], 'Aucune évaluation.');
        self::assertSame(1, $context['synthesis_calls'], 'Une seule synthèse.');
        self::assertSame(2, $context['llm_calls'], 'Planification + synthèse.');
        self::assertSame(0, $context['context_profile_chars'], 'Question sans rapport avec le profil : aucun profil transmis.');
        self::assertSame(0, $context['context_memory_chars'], 'Question sans mot significatif : aucune mémoire transmise.');
        self::assertGreaterThan(0, $context['context_total_chars'], 'Les volumes de contexte sont mesurés.');
        self::assertArrayNotHasKey('question', $context, 'Aucune donnée personnelle dans la trace.');
    }

    /** Pipeline du mode local branché sur un middleware mocké (réponses ordonnées). */
    private function service(MockHttpClient $http, ChatMessageRepository $messagesRepo, KeyValueRepository $keyValues, ?ChatMetaEngineRegistry $metaEngines = null, ?ChatUserProfileRepository $profiles = null, ?ChatMessageRepository $memoryRepo = null, ?LoggerInterface $logger = null): ChatLocalPipelineService
    {
        $client = new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token');
        $research = new ChatResearchService($client, $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues), $metaEngines);

        return new ChatLocalPipelineService($client, $research, $this->contextBuilder($messagesRepo, $profiles, $memoryRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues), $logger);
    }

    private function conversation(): array
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('investigator'));
        $userMessage = $this->message($conversation, ChatMessageRole::User, 'Comparatif fiabilité des chauffe-eaux thermodynamiques en 2026 ?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);

        return [$conversation, $userMessage, $assistantMessage];
    }

    private function messagesRepo(array $messages): ChatMessageRepository
    {
        $messagesRepo = $this->createMock(ChatMessageRepository::class);
        $messagesRepo->method('findByConversationOrdered')->willReturn($messages);

        return $messagesRepo;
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

    private function searchResponse(array $results): MockResponse
    {
        return new MockResponse(json_encode(['results' => $results]));
    }

    private function extractResponse(array $extracts): MockResponse
    {
        return new MockResponse(json_encode(['extracts' => $extracts]));
    }

    /**
     * MIN_TOURS supprimé : une décision « answer » dès le tour 1 va directement
     * à la synthèse, sans tour de recoupement imposé. Le middleware reçoit le
     * niveau « local » (et non « research ») pour l'évaluation et la synthèse.
     */
    public function testAnswerDecisionAtFirstTurnGoesStraightToSynthesis(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            // 1. planification du tour 1 (profil interne fast) : la question
            //    brute est toujours recherchée en premier, puis la variante.
            $this->chatResponse('{"queries": ["chauffe-eau thermodynamique fiabilité"]}'),
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([
                ['title' => 'Forum B', 'url' => 'https://b.example/forum', 'content' => 'Extrait B', 'engine' => 'duckduckgo'],
            ]),
            // 2. extraction plein texte
            $this->extractResponse([
                ['url' => 'https://a.example/guide', 'ok' => true, 'text' => 'TEXTE COMPLET A'],
                ['url' => 'https://b.example/forum', 'ok' => true, 'text' => 'TEXTE COMPLET B'],
            ]),
            // 3. évaluation du tour 1 : conclusion immédiate
            $this->chatResponse('{"decision": "answer", "reason": "les extraits couvrent la question"}'),
            // 4. synthèse finale streamée — aucun tour 2
            $this->streamResponse(['Réponse directe ', 'citée [1] et [2].']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $events = [];
        $emit = static function (string $event, array $payload) use (&$events): void {
            $events[] = [$event, $payload];
        };
        $result = $service->runWithEvents($assistantMessage, $emit);

        self::assertSame('Réponse directe citée [1] et [2].', $result['content']);
        self::assertSame([
            ['id' => 1, 'title' => 'Guide A', 'url' => 'https://a.example/guide'],
            ['id' => 2, 'title' => 'Forum B', 'url' => 'https://b.example/forum'],
        ], $result['sources']);

        // Étapes : un seul tour, pas d'évaluation de recoupement, synthèse.
        $stages = array_values(array_map(
            static fn (array $e): array => [$e[1]['stage'], $e[1]['message']],
            array_filter($events, static fn (array $e): bool => $e[0] === 'stage'),
        ));
        self::assertSame([
            ['planning', 'Mode local : recherche approfondie, comptez plusieurs minutes…'],
            ['search', 'Tour 1/4 : recherche web (2 requête(s))…'],
            ['reading', 'Tour 1/4 : lecture des pages trouvées…'],
            ['assessment', 'Tour 1/4 : évaluation des éléments collectés…'],
            ['synthesis', 'Synthèse finale…'],
        ], $stages);

        // Une seule recherche : la question brute + la variante du tour 1.
        self::assertCount(2, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));

        // Requêtes middleware : planification sur le profil fast, évaluation et
        // synthèse sur le niveau « local » (et plus « research »).
        $chatBodies = array_map(
            static fn (array $r): array => json_decode((string) $r['options']['body'], true),
            array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions'))),
        );
        self::assertCount(3, $chatBodies, 'Planification, une seule évaluation, synthèse : aucun tour supplémentaire.');
        self::assertSame('fast', $chatBodies[0]['level']);
        self::assertSame('local', $chatBodies[1]['level']);
        self::assertSame('local', $chatBodies[2]['level']);
        self::assertTrue($chatBodies[2]['stream']);
    }

    /**
     * « research_more » avec next_queries : exactement un tour de recherche de
     * plus ; les sources sont dédupliquées par URL entre les tours et
     * renumérotées globalement.
     */
    public function testResearchMoreTriggersExactlyOneMoreSearchTurnAndDeduplicatesSources(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            // tour 1 : la question brute + la variante du LLM
            $this->chatResponse('{"queries": ["chauffe-eau thermodynamique fiabilité"]}'),
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([
                ['title' => 'Forum B', 'url' => 'https://b.example/forum', 'content' => 'Extrait B', 'engine' => 'duckduckgo'],
            ]),
            $this->extractResponse([['url' => 'https://a.example/guide', 'ok' => true, 'text' => 'TEXTE A'], ['url' => 'https://b.example/forum', 'ok' => false]]),
            $this->chatResponse('{"decision": "research_more", "reason": "COP manquant", "next_queries": ["COP réel chauffe-eau thermodynamique"]}'),
            // tour 2 : un doublon d'URL et une nouvelle source
            $this->searchResponse([
                ['title' => 'Doublon', 'url' => 'https://a.example/guide', 'content' => 'déjà vu', 'engine' => 'duckduckgo'],
                ['title' => 'Mesures COP', 'url' => 'https://d.example/cop', 'content' => 'Extrait D', 'engine' => 'duckduckgo'],
            ]),
            $this->extractResponse([['url' => 'https://d.example/cop', 'ok' => true, 'text' => 'TEXTE D']]),
            $this->chatResponse('{"decision": "answer", "reason": "suffisant"}'),
            // synthèse finale
            $this->streamResponse(['Comparatif complet ', 'avec [1][2][3].']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        // Doublon du tour 2 ignoré, sources renumérotées globalement 1..3.
        self::assertSame('Comparatif complet avec [1][2][3].', $result['content']);
        self::assertSame([
            ['id' => 1, 'title' => 'Guide A', 'url' => 'https://a.example/guide'],
            ['id' => 2, 'title' => 'Forum B', 'url' => 'https://b.example/forum'],
            ['id' => 3, 'title' => 'Mesures COP', 'url' => 'https://d.example/cop'],
        ], $result['sources']);

        // 3 recherches web : 2 au tour 1 (question brute + variante), 1 au
        // tour 2 — la requête du tour 2 vient de l'évaluation.
        $searches = array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        self::assertCount(3, $searches);
        parse_str(parse_url($searches[2]['url'], PHP_URL_QUERY), $query);
        self::assertSame('COP réel chauffe-eau thermodynamique', $query['q']);

        // Exactement une évaluation de plus (tour 2), puis la synthèse.
        $chatBodies = array_map(
            static fn (array $r): string => (string) $r['options']['body'],
            array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions'))),
        );
        self::assertCount(4, $chatBodies, 'Planification + 2 évaluations + synthèse.');
        self::assertStringContainsString('TOUR DE RECHERCHE : 2 sur 4', $chatBodies[2]);
    }

    /**
     * JSON d'évaluation illisible : repli sûr « answer » — et depuis la
     * suppression du tour minimal, la synthèse suit immédiatement, sans tour 2.
     */
    public function testInvalidAssessmentJsonFallsBackToAnsweringImmediately(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": ["question de recherche"]}'),
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([]),
            $this->extractResponse([]),
            // évaluation illisible : repli « answer », synthèse immédiate
            $this->chatResponse('Je pense que les sources suffisent (pas de JSON).'),
            $this->streamResponse(['Réponse malgré tout.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        self::assertSame('Réponse malgré tout.', $result['content']);
        // Planification + 1 évaluation + synthèse : pas de tour de recoupement.
        self::assertCount(3, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions')));
        self::assertCount(2, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        self::assertCount(1, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/extract')));
    }

    /**
     * « research_more » sans aucune next_queries : la boucle ne peut rien
     * chercher de plus, elle s'arrête et la synthèse finale a lieu.
     */
    public function testResearchMoreWithoutNextQueriesStopsTheLoop(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": ["requête initiale"]}'),
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([]),
            $this->extractResponse([]),
            $this->chatResponse('{"decision": "research_more", "reason": "doute", "next_queries": []}'),
            $this->streamResponse(['Réponse avec limites.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        self::assertSame('Réponse avec limites.', $result['content']);
        self::assertCount(2, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        self::assertCount(3, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions')));
    }

    public function testPipelineAsksUserWhenInformationIsMissing(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": ["quel chauffage choisir"]}'),
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([
                ['title' => 'Doublon', 'url' => 'https://a.example/guide', 'content' => 'déjà vu', 'engine' => 'duckduckgo'],
            ]),
            $this->extractResponse([['url' => 'https://a.example/guide', 'ok' => false]]),
            $this->chatResponse('{"decision": "ask_user", "reason": "dépend du logement", "missing": ["surface du logement", "budget"]}'),
            // message de clarification streamé
            $this->streamResponse(['Quelle est la surface du logement ?']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $events = [];
        $emit = static function (string $event, array $payload) use (&$events): void {
            $events[] = [$event, $payload];
        };
        $result = $service->runWithEvents($assistantMessage, $emit);

        self::assertSame('Quelle est la surface du logement ?', $result['content']);
        // Les sources déjà collectées accompagnent la demande de précisions.
        self::assertSame([
            ['id' => 1, 'title' => 'Guide A', 'url' => 'https://a.example/guide'],
        ], $result['sources']);
        self::assertContains(
            ['synthesis', 'Des précisions de l\'utilisateur sont nécessaires : rédaction de la demande…'],
            array_map(
                static fn (array $e): array => [$e[1]['stage'], $e[1]['message']],
                array_filter($events, static fn (array $e): bool => $e[0] === 'stage'),
            ),
        );

        // La clarification reçoit les informations manquantes identifiées.
        $chatBodies = array_map(
            static fn (array $r): string => (string) $r['options']['body'],
            array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions'))),
        );
        self::assertStringContainsString('surface du logement', $chatBodies[2]);
    }

    /**
     * Relance (une réponse assistant existe déjà) dont le plan ne renvoie
     * aucune requête : réponse directe — zéro recherche web, zéro extraction,
     * zéro évaluation (un seul appel LLM de synthèse).
     */
    public function testFollowUpWithoutPlanAnswersDirectlyWithZeroSearchAndZeroAssessment(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('investigator'));
        $firstQuestion = $this->message($conversation, ChatMessageRole::User, 'Quel chauffe-eau thermodynamique choisir ?', ChatMessageStatus::Done);
        $firstReply = $this->message($conversation, ChatMessageRole::Assistant, 'Le modèle X est recommandé.', ChatMessageStatus::Done);
        $followUp = $this->message($conversation, ChatMessageRole::User, 'Et quelle est sa garantie ?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);
        $messagesRepo = $this->messagesRepo([$firstQuestion, $firstReply, $followUp, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            // Planification de relance : aucune requête → réponse directe.
            $this->chatResponse('{"queries": [], "shopping": []}'),
            // Synthèse directe streamée (variante _DIRECT du prompt de synthèse).
            $this->streamResponse(['La garantie est de ', '5 ans.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $events = [];
        $emit = static function (string $event, array $payload) use (&$events): void {
            $events[] = [$event, $payload];
        };
        $result = $service->runWithEvents($assistantMessage, $emit);

        self::assertSame('La garantie est de 5 ans.', $result['content']);
        self::assertSame([], $result['sources']);

        // Zéro recherche web, zéro extraction : aucune requête /search ni /extract.
        self::assertCount(0, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        self::assertCount(0, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/extract')));

        // Un seul appel LLM streamé après la planification : aucune évaluation.
        $chatRequests = array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions')));
        self::assertCount(2, $chatRequests);
        $planBody = json_decode((string) $chatRequests[0]['options']['body'], true);
        self::assertSame('fast_low', $planBody['level'], 'Une relance est planifiée par le profil fast_low.');
        $synthesisBody = json_decode((string) $chatRequests[1]['options']['body'], true);
        self::assertSame('local', $synthesisBody['level']);
        self::assertTrue($synthesisBody['stream']);
        // Prompt de synthèse « direct » : aucun appel d'évaluation entre les deux.
        self::assertStringStartsWith('Tu es un assistant conversationnel.', $synthesisBody['messages'][0]['content']);
        self::assertStringContainsString("aucune recherche web n'a été faite", $synthesisBody['messages'][0]['content']);

        // Étapes : planification puis synthèse directe, sans tour ni évaluation.
        $stages = array_values(array_map(
            static fn (array $e): string => $e[1]['stage'],
            array_filter($events, static fn (array $e): bool => $e[0] === 'stage'),
        ));
        self::assertSame(['planning', 'synthesis'], $stages);
    }

    /**
     * Le plafond par tour empêche le tour 1 de consommer tout le budget de
     * sources ; atteindre le plafond cumulé (5, le quota du mode) arrête la
     * boucle sans évaluation supplémentaire.
     */
    public function testPerTurnSourceCapKeepsBudgetForRecoupment(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $turnOne = [];
        for ($i = 1; $i <= 12; ++$i) {
            $turnOne[] = ['title' => 'T1-'.$i, 'url' => 'https://n'.$i.'.example', 'content' => 'Extrait', 'engine' => 'duckduckgo'];
        }
        $turnTwo = [];
        for ($i = 13; $i <= 20; ++$i) {
            $turnTwo[] = ['title' => 'T2-'.$i, 'url' => 'https://n'.$i.'.example', 'content' => 'Extrait', 'engine' => 'duckduckgo'];
        }

        $requests = [];
        $responses = [
            // Plan d'une première question : une requête, la recherche web
            // s'arrête dès que son quota de slots est rempli.
            $this->chatResponse('{"queries": ["comparatif chauffe-eau thermodynamique"]}'),
            $this->searchResponse($turnOne),
            $this->extractResponse([]),
            $this->chatResponse('{"decision": "research_more", "reason": "manque", "next_queries": ["recoupement"]}'),
            $this->searchResponse($turnTwo),
            $this->extractResponse([]),
            $this->streamResponse(['Réponse.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        // 12 résultats au tour 1 : 3 retenus (plafond par tour) ; 2 au tour 2
        // (les slots restants) → 5 sources cumulées, le quota du mode. La boucle
        // passe alors directement à la synthèse (pas d'évaluation après le tour 2).
        self::assertCount(5, $result['sources']);
        self::assertSame(range(1, 5), array_column($result['sources'], 'id'));
        self::assertSame('https://n1.example', $result['sources'][0]['url']);
        self::assertSame('https://n14.example', $result['sources'][4]['url']);
        // Planification + évaluation du tour 1 + synthèse : pas de 2e évaluation.
        self::assertCount(3, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions')));
    }

    public function testTurnCapStopsLoopingAndAnswers(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": ["requête initiale"]}'),
            // tour 1 : question brute + requête du LLM
            $this->searchResponse([['title' => 'S1', 'url' => 'https://s1.example', 'content' => 'x', 'engine' => 'duckduckgo']]),
            $this->searchResponse([['title' => 'S2', 'url' => 'https://s2.example', 'content' => 'x', 'engine' => 'duckduckgo']]),
            $this->extractResponse([]),
            $this->chatResponse('{"decision": "research_more", "reason": "manque", "next_queries": ["q2"]}'),
            $this->searchResponse([['title' => 'S3', 'url' => 'https://s3.example', 'content' => 'x', 'engine' => 'duckduckgo']]),
            $this->extractResponse([]),
            $this->chatResponse('{"decision": "research_more", "reason": "manque", "next_queries": ["q3"]}'),
            $this->searchResponse([['title' => 'S4', 'url' => 'https://s4.example', 'content' => 'x', 'engine' => 'duckduckgo']]),
            $this->extractResponse([]),
            $this->chatResponse('{"decision": "research_more", "reason": "manque", "next_queries": ["q4"]}'),
            // tour 4 : doublon → rien de nouveau, pas d'extraction
            $this->searchResponse([['title' => 'S1 (doublon)', 'url' => 'https://s1.example', 'content' => 'x', 'engine' => 'duckduckgo']]),
            $this->chatResponse('{"decision": "research_more", "reason": "manque", "next_queries": ["q5 — jamais exécutée"]}'),
            // synthèse finale après 4 tours
            $this->streamResponse(['Réponse bornée à 4 tours.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        self::assertSame('Réponse bornée à 4 tours.', $result['content']);
        // 5 recherches web : 2 au tour 1 (question brute + variante), 1 par tour suivant.
        self::assertCount(5, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        // Les sources des 4 tours sont cumulées, dédupliquées et renumérotées.
        self::assertSame(
            ['https://s1.example', 'https://s2.example', 'https://s3.example', 'https://s4.example'],
            array_column($result['sources'], 'url'),
        );
        self::assertSame([1, 2, 3, 4], array_column($result['sources'], 'id'));
        // Le tour 5 demandé par la dernière évaluation n'est jamais exécuté :
        // le numéro de tour dans le message user plafonne à 4/4.
        $chatBodies = array_map(
            static fn (array $r): string => (string) $r['options']['body'],
            array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions'))),
        );
        self::assertStringContainsString('TOUR DE RECHERCHE : 4 sur 4', $chatBodies[4]);
    }

    public function testBuiltInPromptsSubstitutePlaceholders(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": ["requête"]}'),
            $this->searchResponse([['title' => 'S1', 'url' => 'https://s1.example', 'content' => 'x', 'engine' => 'duckduckgo']]),
            $this->searchResponse([]),
            $this->extractResponse([]),
            $this->chatResponse('{"decision": "answer", "reason": "ok"}'),
            $this->streamResponse(['Réponse.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $service->runWithEvents($assistantMessage, static function (): void {});

        $chatBodies = array_map(
            static fn (array $r): array => json_decode((string) $r['options']['body'], true),
            array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions'))),
        );
        // Évaluation : prompt figé dans le code, placeholders substitués.
        $assessment = $chatBodies[1]['messages'][0]['content'];
        self::assertStringStartsWith('Tu évalues si des extraits de recherche web suffisent', $assessment);
        self::assertStringContainsString('en français', $assessment, '{language} substitué.');
        self::assertStringContainsString('entre 1 et 5 requêtes', $assessment, '{max_next_queries} substitué.');
        self::assertStringContainsString('répartition des 5 sources', $assessment, '{meta_slots} substitué : le quota du mode.');
        self::assertStringNotContainsString('{meta_slots}', $assessment);
        self::assertStringNotContainsString('{max_next_queries}', $assessment);
        // Le tour et le minimum imposé ne sont que dans le message utilisateur :
        // le system reste identique d'un tour à l'autre (cache de prompt llama.cpp).
        self::assertStringNotContainsString('{turn}', $assessment);
        self::assertStringContainsString(
            'TOUR DE RECHERCHE : 1 sur 4',
            $chatBodies[1]['messages'][array_key_last($chatBodies[1]['messages'])]['content'],
            'Le message utilisateur porte le tour en cours (n sur 4).',
        );

        // Synthèse : prompt public du mode local (haute fiabilité), {preferred_sources}
        // substitué, règle de longueur déplacée en fin de message utilisateur.
        $synthesis = $chatBodies[2]['messages'][0]['content'];
        self::assertStringStartsWith('Tu es un assistant de recherche web de haute fiabilité.', $synthesis);
        self::assertStringContainsString('wikipedia.org, reddit.com', $synthesis);
        self::assertStringNotContainsString('{preferred_sources}', $synthesis);
        self::assertStringNotContainsString('{length_rule}', $synthesis);
        self::assertStringContainsString(
            'LONGUEUR DE RÉPONSE IMPÉRATIVE :',
            $chatBodies[2]['messages'][array_key_last($chatBodies[2]['messages'])]['content'],
            'La règle de longueur est portée par le message utilisateur.',
        );
    }

    /**
     * Modèle occupé ou indisponible pendant l'évaluation : l'exception remonte
     * (le message passe en Waiting et est retenté), aucun repli dégradé.
     */
    public function testBusyExceptionFromAssessmentPropagates(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            // Plan d'une première question : une requête, donc deux recherches
            // web qui rendent la même page (dédupliquée par URL).
            $this->chatResponse('{"queries": ["guide chauffe-eau"]}'),
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->extractResponse([['url' => 'https://a.example/guide', 'ok' => true, 'text' => 'TEXTE A']]),
            // évaluation : modèle occupé
            new MockResponse('{"detail": "busy"}', ['http_code' => 409]),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        try {
            $service->runWithEvents($assistantMessage, static function (): void {});
            self::fail('L\'exception occupé/indisponible doit remonter.');
        } catch (ChatMiddlewareException $e) {
            self::assertSame(ChatMiddlewareException::REASON_BUSY, $e->reason);
        }
    }

    /**
     * Compatibilité : une évaluation sans clé "meta" n'appelle aucun moteur
     * (parsing tolérant, rien n'est lancé automatiquement).
     */
    public function testAssessmentWithoutMetaKeyRunsNoMetaEngine(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();
        $wiki = new FauxMetaMoteur('wiki', [['title' => 'Méta wiki', 'url' => 'https://wiki.example/page', 'content' => 'extrait']]);
        $registry = new ChatMetaEngineRegistry([$wiki], $keyValues);

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": ["question de recherche"]}'),
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([]),
            $this->extractResponse([]),
            // Évaluation sans clé "meta" : décision answer, aucun outil.
            $this->chatResponse('{"decision": "answer", "reason": "suffisant"}'),
            $this->streamResponse(['Réponse finale.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues, $registry);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        self::assertSame(0, $wiki->nbAppels, 'Sans "meta" dans l’évaluation, aucun moteur n’est interrogé.');
        self::assertNotContains('https://wiki.example/page', array_column($result['sources'], 'url'));
    }

    /**
     * Évaluation « research_more » avec une clé "meta" : le moteur reçoit sa
     * requête dédiée au tour suivant et ses sources entrent dans les résultats.
     */
    public function testResearchMoreWithMetaSelectionSendsDedicatedQueryToEngine(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();
        $wiki = new FauxMetaMoteur('wiki', [['title' => 'Méta wiki', 'url' => 'https://wiki.example/page', 'content' => 'extrait spécialisé']]);
        $registry = new ChatMetaEngineRegistry([$wiki], $keyValues);

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": ["question de recherche"]}'),
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([]),
            $this->extractResponse([]),
            // Évaluation du tour 1 : un tour de plus, avec un outil choisi.
            $this->chatResponse('{"decision": "research_more", "reason": "manque", "next_queries": ["approfondissement"], "meta": {"wiki": "requête dédiée wiki"}}'),
            // Tour 2 : recherche générale + moteur sélectionné.
            $this->searchResponse([
                ['title' => 'Guide B', 'url' => 'https://b.example/guide', 'content' => 'Extrait B', 'engine' => 'duckduckgo'],
            ]),
            $this->extractResponse([]),
            $this->chatResponse('{"decision": "answer", "reason": "suffisant"}'),
            $this->streamResponse(['Réponse finale.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues, $registry);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        self::assertSame(1, $wiki->nbAppels, 'Le moteur sélectionné est interrogé une fois (tour 2).');
        self::assertSame('requête dédiée wiki', $wiki->derniereRequete, 'Le moteur reçoit la requête dédiée de l’évaluation.');
        self::assertContains('https://wiki.example/page', array_column($result['sources'], 'url'), 'La source méta du tour 2 figure dans les sources cumulées.');

        // Le prompt d'évaluation présente les moteurs autorisés ET la recherche
        // web générale comme des outils du même quota de 5 sources.
        $assessment = json_decode(
            (string) array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions')))[1]['options']['body'],
            true,
        );
        $system = $assessment['messages'][0]['content'];
        self::assertStringContainsString('"wiki" (Faux moteur wiki)', $system, 'Le moteur autorisé est présenté au modèle.');
        self::assertStringContainsString('"searxng" (Recherche web générale)', $system, 'La recherche web générale est un outil à part entière.');
        self::assertStringContainsString('Budget : 5 sources', $system, 'Le quota du mode local est annoncé au modèle.');
    }

    /**
     * L'évaluateur (scope None) ne reçoit ni profil utilisateur ni mémoire :
     * son prompt ne peut pas fuiter de données personnelles vers le modèle.
     */
    public function testAssessmentPromptCarriesNoProfileNorMemory(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn((new ChatUserProfile($conversation->getUser()))->setProfile('Habite à Lyon avec une chaudière à granulés.'));
        $memoryRepo = $this->createMock(ChatMessageRepository::class);
        $memoryRepo->method('searchKeywords')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)
                ->setStatus(ChatMessageStatus::Done)->setContent('x')
                ->setSummary('La chaudière a été entretenue en octobre.')->setKeywords(['chaudière']),
        ]);

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": ["chaudière à granulés avis"]}'),
            $this->searchResponse([
                ['title' => 'Retour d\'expérience chaudière', 'url' => 'https://retour.example/chaudiere', 'content' => 'rendement confirmé'],
            ]),
            // Deuxième requête du tour (question brute + variante) : quota non atteint.
            $this->searchResponse([]),
            $this->extractResponse([]),
            $this->chatResponse('{"decision": "answer", "reason": "sources suffisantes"}'),
            $this->streamResponse(['Synthèse finale.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $this->keyValues(), null, $profiles, $memoryRepo);

        $service->runWithEvents($assistantMessage, static function (): void {});

        // Le prompt d'évaluation ne contient ni la section profil ni la
        // section mémoire, contrairement à la synthèse (scope Relevant).
        $prompts = [];
        foreach ($requests as $request) {
            if (!str_contains($request['url'], '/v1/chat/completions')) {
                continue;
            }
            $body = json_decode((string) $request['options']['body'], true);
            $prompts[] = (string) $body['messages'][0]['content'];
        }
        $assessment = array_values(array_filter(
            $prompts,
            static fn (string $prompt): bool => str_contains($prompt, 'Tu évalues si des extraits'),
        ));
        self::assertCount(1, $assessment, 'Un seul appel d\'évaluation sur le tour.');
        self::assertStringNotContainsString('Profil utilisateur', $assessment[0], 'Aucun profil dans le prompt d\'évaluation.');
        self::assertStringNotContainsString('SOUVENIRS DE CONVERSATIONS', $assessment[0], 'Aucune mémoire dans le prompt d\'évaluation.');
    }

    /** Un plan « shopping » sans requête web déclenche bien la recherche (métamoteur + catégorie SearXNG). */
    public function testShoppingPlanStillSearchesWithoutWebQueries(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            // 1. planification : requête produit, aucune requête web générale
            $this->chatResponse('{"queries": [], "shopping": ["poêle à granulés"]}'),
            // 2. métamoteur shopping (première requête produit)
            new MockResponse(json_encode([
                'results' => [
                    ['site' => 'amazon.fr', 'title' => 'Poêle granulés 7 kW', 'price' => '1499,00 €', 'url' => 'https://www.amazon.fr/dp/p1'],
                ],
            ])),
            // 3. catégorie SearXNG « shopping »
            $this->searchResponse([
                ['title' => 'Poêle granulés AliExpress', 'url' => 'https://fr.aliexpress.com/item/2.html', 'content' => '1280 €'],
            ]),
            // 4. recherche générale : sur une première question, la question
            //    brute est cherchée en plus de la requête produit
            $this->searchResponse([]),
            // 5. extraction plein texte des offres retenues
            $this->extractResponse([]),
            // 6. évaluation : un tour suffit
            $this->chatResponse('{"decision": "answer", "reason": "offres suffisantes"}'),
            // 7. synthèse finale streamée
            $this->streamResponse(['Voici les offres trouvées.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        // Une recherche produit passe par la catégorie SearXNG « shopping » et par
        // le métamoteur : la décision « shopping_search » n'est pas court-circuitée.
        $searches = array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        self::assertGreaterThanOrEqual(1, count($searches), 'Le plan shopping déclenche bien une recherche.');
        parse_str((string) parse_url($searches[0]['url'], PHP_URL_QUERY), $qs);
        self::assertSame('poêle à granulés', $qs['q'], 'La requête produit est transmise telle quelle à SearXNG.');
        self::assertSame('shopping', $qs['categories'], 'La recherche passe par la catégorie « shopping ».');
        self::assertCount(1, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/shopping')), 'Le métamoteur shopping est appelé avec la requête produit.');
        self::assertContains('https://www.amazon.fr/dp/p1', array_column($result['sources'], 'url'), 'Les offres produits entrent dans les sources cumulées.');
    }

    /** Un plan JSON illisible déclenche le repli sur la question brute. */
    public function testInvalidPlanJsonStillSearchesTheRawQuestion(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            // 1. planification : sortie inexploitable (pas du JSON)
            $this->chatResponse('pas du json'),
            // 2. recherche générale de la question brute (repli)
            $this->searchResponse([
                ['title' => 'Source brute', 'url' => 'https://brut.example/page', 'content' => 'extrait', 'engine' => 'duckduckgo'],
            ]),
            // 3. extraction plein texte de la source trouvée
            $this->extractResponse([]),
            // 4. évaluation : un tour suffit
            $this->chatResponse('{"decision": "answer", "reason": "couvert"}'),
            // 5. synthèse finale streamée
            $this->streamResponse(['Réponse malgré le repli.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        $searches = array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        self::assertCount(1, $searches, 'Une seule recherche : la question brute du repli.');
        parse_str((string) parse_url($searches[0]['url'], PHP_URL_QUERY), $qs);
        self::assertSame(
            'Comparatif fiabilité des chauffe-eaux thermodynamiques en 2026 ?',
            $qs['q'],
            'La question brute est recherchée telle quelle.',
        );
        self::assertSame('Réponse malgré le repli.', $result['content']);
    }

    /**
     * « research_more » avec diagnostic de couverture : la requête du tour 2
     * cible précisément les dimensions manquantes annoncées par l'évaluation,
     * l'évaluateur reçoit la provenance complète (référence seule pour la page
     * Reddit jamais lue) et la trace journalise la décision, la couverture
     * manquante et les compteurs de sources cumulées / réellement lues.
     */
    public function testResearchMoreAvecCoverageCibleLesDimensionsManquantes(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            // 1. planification du tour 1 : une variante LLM (la question brute
            //    est toujours recherchée en premier, donc 2 recherches au tour 1).
            $this->chatResponse('{"queries": ["comparatif chauffe-eau thermodynamique 2026"]}'),
            // 2. recherche de la question brute : un article généraliste, une
            //    référence Reddit sans extrait, un résultat hors sujet.
            $this->searchResponse([
                ['title' => 'Guide des chauffe-eaux', 'url' => 'https://guide.example/chauffe-eaux', 'content' => 'Les chauffe-eaux thermodynamiques progressent vite et séduisent de nombreux foyers.', 'engine' => 'duckduckgo'],
                ['title' => 'Discussion Reddit', 'url' => 'https://reddit.example/r/thread', 'content' => '', 'engine' => 'duckduckgo'],
                ['title' => 'Minecraft', 'url' => 'https://mc.example', 'content' => 'Un jeu de blocs.', 'engine' => 'duckduckgo'],
            ]),
            // 3. recherche de la variante LLM : rien de plus.
            $this->searchResponse([]),
            // 4. extraction : aucune page lue, les extraits de moteur restent tels quels.
            $this->extractResponse([]),
            // 5. évaluation du tour 1 : research_more, avec couverture dimensionnée
            //    et une requête ciblant précisément les dimensions manquantes.
            $this->chatResponse('{"decision": "research_more", "reason": "Les mesures manquent.", "coverage": {"covered": ["identification des modèles"], "partial": ["qualité"], "missing": ["performances mesurées", "consommation énergétique"]}, "next_queries": ["benchmarks COP chauffe-eau thermodynamique 2026"]}'),
            // 6. tour 2 : une seule recherche, celle de l'évaluation.
            $this->searchResponse([
                ['title' => 'Benchmarks COP', 'url' => 'https://bench.example/cop', 'content' => 'COP mesuré.', 'engine' => 'duckduckgo'],
                ['title' => 'Consommation mesurée', 'url' => 'https://mesures.example/conso', 'content' => 'Conso mesurée.', 'engine' => 'duckduckgo'],
            ]),
            // 7. extraction des deux nouvelles pages : les mesures sont obtenues.
            $this->extractResponse([
                ['url' => 'https://bench.example/cop', 'ok' => true, 'text' => 'Mesures COP sur 12 appareils : 2,8 à 3,9.'],
                ['url' => 'https://mesures.example/conso', 'ok' => true, 'text' => 'Consommation mesurée sur un an.'],
            ]),
            // 8. synthèse finale streamée (budget de 5 sources atteint).
            $this->streamResponse(['Réponse.']),
        ];
        $traces = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message, array $context = []) use (&$traces): void {
            $traces[] = ['message' => $message, 'context' => $context];
        });
        $service = $this->service($this->httpMock($requests, $responses), $messagesRepo, $keyValues, null, null, null, $logger);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        // 3 recherches web : question brute + variante au tour 1, requête
        // ciblée de l'évaluation au tour 2.
        $searches = array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        self::assertCount(3, $searches, 'Deux recherches au tour 1, la requête ciblée au tour 2.');
        parse_str((string) parse_url($searches[2]['url'], PHP_URL_QUERY), $query);
        self::assertSame(
            'benchmarks COP chauffe-eau thermodynamique 2026',
            $query['q'],
            'La requête du tour 2 vise exactement la dimension manquante annoncée.',
        );

        // L'évaluation est le 2e appel chat : elle reçoit les recherches déjà
        // effectuées, la référence seule de la page jamais lue, et les règles
        // d'évaluation dimensionnelle (l'ancienne règle d'accord des sources
        // a disparu du prompt).
        $chatBodies = array_map(
            static fn (array $r): array => json_decode((string) $r['options']['body'], true),
            array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions'))),
        );
        self::assertCount(3, $chatBodies, 'Planification + une évaluation + synthèse (budget de sources atteint).');
        $assessment = $chatBodies[1];
        $assessmentUser = $assessment['messages'][array_key_last($assessment['messages'])]['content'];
        self::assertStringContainsString('RECHERCHES DÉJÀ EFFECTUÉES', $assessmentUser, 'Les requêtes passées sont listées à l\'évaluateur.');
        self::assertStringContainsString('page non consultée : référence seule', $assessmentUser, 'La page Reddit jamais extraite est présentée comme référence seule.');
        $assessmentSystem = $assessment['messages'][0]['content'];
        self::assertStringContainsString('Décompose la question en dimensions', $assessmentSystem, 'Méthode : décomposition de la question en dimensions factuelles.');
        self::assertStringContainsString('ne suffisent jamais à eux seuls', $assessmentSystem, 'Références non consultées et extraits généralistes : jamais une preuve suffisante.');
        self::assertStringNotContainsString("si des sources fiables s'accordent", $assessmentSystem, 'L\'ancienne règle d\'accord des sources a disparu du prompt d\'évaluation.');

        // Trace : décision, couverture manquante, sources cumulées et lues.
        self::assertCount(1, $traces, 'Une seule ligne de trace par génération.');
        self::assertSame('Chat local : pipeline terminé', $traces[0]['message']);
        $context = $traces[0]['context'];
        self::assertSame('research_more', $context['assessment_decisions'], 'La décision de l\'évaluation est tracée.');
        self::assertStringContainsString('performances mesurées', $context['coverage_missing'], 'Les dimensions manquantes du dernier diagnostic sont tracées.');
        self::assertSame(5, $context['sources_total'], 'Cinq sources cumulées (3 au tour 1 + 2 au tour 2).');
        self::assertSame(2, $context['sources_fetched'], 'Deux pages réellement lues en entier (tour 2).');
        self::assertSame(0, $context['assessment_invalid'], 'Évaluation JSON valide : aucun repli compté.');
        self::assertSame(2, $context['search_turns'], 'Deux tours de recherche.');

        self::assertSame('Réponse.', $result['content']);
        self::assertCount(5, $result['sources'], 'Les sources des deux tours sont cumulées sans dépasser le quota.');
    }

    /**
     * JSON d'évaluation illisible : le repli sûr « answer » est tracé
     * (assessment_invalid à 1, décision « answer »), la synthèse finale a
     * quand même lieu, et la trace reste une ligne unique.
     */
    public function testEvaluationInvalideEstTraceeEtRetombeSurAnswer(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": ["comparatif chauffe-eau"]}'),
            // Tour 1 : question brute puis variante LLM.
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([]),
            $this->extractResponse([['url' => 'https://a.example/guide', 'ok' => true, 'text' => 'TEXTE COMPLET A']]),
            // Évaluation illisible : repli « answer », synthèse immédiate.
            $this->chatResponse('ceci n\'est pas du json'),
            $this->streamResponse(['Réponse.']),
        ];
        $traces = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message, array $context = []) use (&$traces): void {
            $traces[] = ['message' => $message, 'context' => $context];
        });
        $service = $this->service($this->httpMock($requests, $responses), $messagesRepo, $keyValues, null, null, null, $logger);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        // La synthèse finale a lieu malgré l'évaluation illisible.
        self::assertSame('Réponse.', $result['content']);
        self::assertCount(
            3,
            array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions')),
            'Planification + évaluation + synthèse : aucun tour de recherche supplémentaire.',
        );

        // Une seule ligne de trace, avec le repli compté et la décision « answer ».
        self::assertCount(1, $traces, 'Une seule ligne de trace par génération.');
        self::assertSame('Chat local : pipeline terminé', $traces[0]['message']);
        self::assertSame(1, $traces[0]['context']['assessment_invalid'], 'Le JSON invalide est compté comme évaluation invalide.');
        self::assertSame('answer', $traces[0]['context']['assessment_decisions'], 'Le repli sûr est une décision « answer ».');
    }

    /**
     * Relance sans recherche : les sources persistées de la dernière réponse
     * assistant (provenance titre — url, sans extraits) sont réinjectées dans
     * la synthèse directe, et le prompt direct les cadre comme un contexte de
     * travail, jamais comme des preuves vérifiées.
     */
    public function testRelanceSansRechercheReutiliseLaProvenanceDesSourcesPrecedentes(): void
    {
        $conversation = (new ChatConversation())->setUser(new DashboardUser('investigator'));
        $firstQuestion = $this->message($conversation, ChatMessageRole::User, 'Comparatif modèles 1B à 4B ?', ChatMessageStatus::Done);
        $firstReply = $this->message($conversation, ChatMessageRole::Assistant, 'Comparatif précédent.', ChatMessageStatus::Done)
            ->setSources([
                ['id' => 1, 'title' => 'Benchmarks CPU 2026', 'url' => 'https://bench.example/cpu2026'],
                ['id' => 2, 'title' => 'Guide RAM', 'url' => 'https://guide.example/ram'],
            ]);
        $followUp = $this->message($conversation, ChatMessageRole::User, 'Parmi les modèles précédents, lequel pour privilégier la qualité ?', ChatMessageStatus::Done);
        $assistantMessage = $this->message($conversation, ChatMessageRole::Assistant, '', ChatMessageStatus::Running);
        $messagesRepo = $this->messagesRepo([$firstQuestion, $firstReply, $followUp, $assistantMessage]);

        $requests = [];
        $responses = [
            // 1. planification de relance : aucune requête → réponse directe.
            $this->chatResponse('{"queries": [], "shopping": [], "meta": {}}'),
            // 2. synthèse directe streamée (variante _DIRECT du prompt de synthèse).
            $this->streamResponse(['Réponse directe.']),
        ];
        $service = $this->service($this->httpMock($requests, $responses), $messagesRepo, $this->keyValues());

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        self::assertSame('Réponse directe.', $result['content']);
        self::assertSame([], $result['sources'], 'Réponse directe : aucune source nouvelle.');
        self::assertCount(0, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')), 'Décision « no_search » : aucun appel /search.');
        self::assertCount(0, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/extract')), 'Décision « no_search » : aucun appel /extract.');

        $chatRequests = array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions')));
        self::assertCount(2, $chatRequests, 'Exactement deux appels LLM : planification + synthèse directe.');
        $synthesisBody = json_decode((string) $chatRequests[1]['options']['body'], true);
        $system = $synthesisBody['messages'][0]['content'];
        self::assertStringContainsString("aucune recherche web n'a été faite", $system, 'Variante directe du prompt de synthèse.');
        self::assertStringContainsString('un contexte de travail, pas des preuves', $system, 'Les échanges précédents ne sont pas des preuves.');

        $lastUser = $synthesisBody['messages'][array_key_last($synthesisBody['messages'])]['content'];
        self::assertStringContainsString('SOURCES DES RECHERCHES PRÉCÉDENTES (provenance uniquement, extraits non retransmis)', $lastUser, 'La provenance des sources précédentes est injectée.');
        self::assertStringContainsString('Benchmarks CPU 2026 — https://bench.example/cpu2026', $lastUser, 'Chaque source précédente figure en « titre — url ».');
        self::assertStringContainsString('Ne les cite pas entre crochets', $lastUser, 'La provenance ne doit pas être citée comme source de cette réponse.');
    }

    /**
     * La mémoire personnelle injectée dans la synthèse est encadrée comme non
     * preuve : l'en-tête « SOUVENIRS DE CONVERSATIONS PASSÉES » la déclare
     * contexte personnel, le system prompt interdit d'en faire un fait vérifié
     * (et de présenter une déclaration d'éditeur comme une mesure), et
     * l'évaluateur (portée None) ne la reçoit pas du tout.
     */
    public function testSyntheseSepareMemoirePersonnelleEtPreuvesDocumentaires(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $memoryRepo = $this->createMock(ChatMessageRepository::class);
        $memoryRepo->method('searchKeywords')->willReturn([
            // Souvenir faux sur le fond (chiffres non vérifiés) : il doit être
            // transmis comme contexte, cadré par l'en-tête non-documentaire.
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)
                ->setStatus(ChatMessageStatus::Done)->setContent('x')
                ->setSummary('Le chauffe-eau XYZ consomme 50 kWh et fonctionne à 100 % de rendement.')
                ->setKeywords(['chauffe', 'consommation']),
        ]);

        $requests = [];
        $responses = [
            $this->chatResponse('{"queries": ["comparatif chauffe-eau thermodynamique"]}'),
            // Tour 1 : question brute puis variante LLM.
            $this->searchResponse([
                ['title' => 'Mesures publiées', 'url' => 'https://mesures.example/page', 'content' => 'COP 3,4', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([]),
            $this->extractResponse([['url' => 'https://mesures.example/page', 'ok' => true, 'text' => 'COP mesuré : 3,4.']]),
            $this->chatResponse('{"decision": "answer", "reason": "couvert", "coverage": {"covered": ["identification des modèles", "performances mesurées"], "partial": [], "missing": []}}'),
            $this->streamResponse(['Réponse.']),
        ];
        $service = $this->service($this->httpMock($requests, $responses), $messagesRepo, $this->keyValues(), null, null, $memoryRepo);

        $service->runWithEvents($assistantMessage, static function (): void {});

        $chatBodies = array_map(
            static fn (array $r): array => json_decode((string) $r['options']['body'], true),
            array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions'))),
        );
        self::assertCount(3, $chatBodies, 'Planification + évaluation + synthèse.');

        // System de la synthèse : les règles anti-preuve personnelle sont là.
        $synthesisSystem = $chatBodies[2]['messages'][0]['content'];
        self::assertStringContainsString('ne sont jamais des preuves documentaires', $synthesisSystem, 'Profil et souvenirs : jamais des preuves documentaires.');
        self::assertStringContainsString('Ne transforme jamais un souvenir en fait vérifié', $synthesisSystem);
        self::assertStringContainsString("N'extrapole aucun chiffre", $synthesisSystem);
        self::assertStringContainsString("ne présente jamais une déclaration d'éditeur comme une mesure", $synthesisSystem);

        // Dernier message user : la mémoire y est injectée (comme contexte),
        // mais sous l'en-tête qui la déclare non documentaire.
        $lastUser = $chatBodies[2]['messages'][array_key_last($chatBodies[2]['messages'])]['content'];
        self::assertStringContainsString(ChatMemoryService::MEMORY_SECTION_HEADER, $lastUser, 'La mémoire est encadrée par son en-tête « jamais des preuves documentaires ».');
        self::assertStringContainsString(
            'Le chauffe-eau XYZ consomme 50 kWh et fonctionne à 100 % de rendement.',
            $lastUser,
            'Le souvenir faux est transmis comme contexte personnel, cadré par l\'en-tête.',
        );

        // L'évaluateur (portée None) ne reçoit aucune mémoire personnelle.
        self::assertStringNotContainsString(
            'SOUVENIRS DE CONVERSATIONS',
            (string) json_encode($chatBodies[1]),
            'Aucune mémoire dans le prompt d\'évaluation.',
        );
    }
}
