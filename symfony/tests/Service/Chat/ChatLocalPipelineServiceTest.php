<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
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

    private function contextBuilder(ChatMessageRepository $messagesRepo): ChatContextBuilder
    {
        $memoryService = new ChatMemoryService(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(ChatMessageRepository::class),
            $this->createMock(ChatUserProfileRepository::class),
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new NullLogger(),
        );

        return new ChatContextBuilder($messagesRepo, $memoryService);
    }

    /** Pipeline du mode local branché sur un middleware mocké (réponses ordonnées). */
    private function service(MockHttpClient $http, ChatMessageRepository $messagesRepo, KeyValueRepository $keyValues, ?ChatMetaEngineRegistry $metaEngines = null): ChatLocalPipelineService
    {
        $client = new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token');
        $research = new ChatResearchService($client, $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues), $metaEngines);

        return new ChatLocalPipelineService($client, $research, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), new ChatProgressStats($keyValues));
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
            $this->chatResponse('{"queries": []}'),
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
            // Plan sans variante : la question brute reste la seule requête.
            $this->chatResponse('{"queries": []}'),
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
}
