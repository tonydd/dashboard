<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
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
use App\Service\Chat\ChatInvestigationService;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\ChatProgressStats;
use App\Service\Chat\ChatReplyTokensStats;
use App\Service\Chat\ChatResearchService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatInvestigationServiceTest extends TestCase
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
            ->setLevel(ChatMessageLevel::Investigation)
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

    /** Service d'investigation branché sur un middleware mocké (réponses ordonnées). */
    private function service(MockHttpClient $http, ChatMessageRepository $messagesRepo, KeyValueRepository $keyValues): ChatInvestigationService
    {
        $client = new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token');
        $research = new ChatResearchService($client, $messagesRepo, $keyValues, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), $this->conversationSearch(), new ChatProgressStats($keyValues));

        return new ChatInvestigationService($client, $research, $this->contextBuilder($messagesRepo), new ChatReplyTokensStats($keyValues), $this->conversationSearch(), new ChatProgressStats($keyValues));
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
     * Le tour 1 ne peut pas conclure : une évaluation qui répond « answer »
     * déclenche quand même le tour de recoupement, avec des requêtes dérivées
     * de la question quand l'évaluation n'en propose pas.
     */
    public function testMinimumTurnsForcesRecoupmentBeforeAnswering(): void
    {
        [$conversation, $userMessage, $assistantMessage] = $this->conversation();
        $messagesRepo = $this->messagesRepo([$userMessage, $assistantMessage]);
        $keyValues = $this->keyValues();

        $requests = [];
        $responses = [
            // 1. planification du premier tour (profil interne fast) : 2 variantes
            $this->chatResponse('{"queries": ["chauffe-eau thermodynamique fiabilité", "COP chauffe-eau 2026"]}'),
            // 2. recherche : une requête HTTP par query — la question brute est
            //    toujours recherchée en premier (première question), puis les variantes
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([
                ['title' => 'Doublon Guide A', 'url' => 'https://a.example/guide', 'content' => 'déjà vu', 'engine' => 'duckduckgo'],
                ['title' => 'Forum B', 'url' => 'https://b.example/forum', 'content' => 'Extrait B', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([
                ['title' => 'Actu C', 'url' => 'https://c.example/actu', 'content' => 'Extrait C', 'engine' => 'google cse'],
            ]),
            // 3. extraction plein texte
            $this->extractResponse([
                ['url' => 'https://a.example/guide', 'ok' => true, 'text' => 'TEXTE COMPLET A'],
                ['url' => 'https://b.example/forum', 'ok' => false],
                ['url' => 'https://c.example/actu', 'ok' => true, 'text' => 'TEXTE COMPLET C'],
            ]),
            // 4. évaluation du tour 1 : le modèle conclut trop tôt (règle du tour
            //    minimal ignorée) → la boucle impose quand même un recoupement
            $this->chatResponse('{"decision": "answer", "reason": "les extraits couvrent la question"}'),
            // 5. tour 2 imposé : angles de recoupement dérivés de la question
            $this->searchResponse([
                ['title' => 'Test D', 'url' => 'https://d.example/test', 'content' => 'Extrait D', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([
                ['title' => 'Doublon A', 'url' => 'https://a.example/guide', 'content' => 'déjà vu', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([
                ['title' => 'Officiel E', 'url' => 'https://e.example/officiel', 'content' => 'Extrait E', 'engine' => 'duckduckgo'],
            ]),
            $this->extractResponse([
                ['url' => 'https://d.example/test', 'ok' => true, 'text' => 'TEXTE COMPLET D'],
                ['url' => 'https://e.example/officiel', 'ok' => false],
            ]),
            // 6. évaluation du tour 2 : recoupement effectué, on répond
            $this->chatResponse('{"decision": "answer", "reason": "recoupement effectué"}'),
            // 7. synthèse finale streamée
            $this->streamResponse(['Réponse fiable ', 'citée [1] et [9] ?']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $events = [];
        $emit = static function (string $event, array $payload) use (&$events): void {
            $events[] = [$event, $payload];
        };
        $result = $service->runWithEvents($assistantMessage, $emit);

        // Citation hors bornes ([9] avec 5 sources) retirée du texte final.
        self::assertSame('Réponse fiable citée [1] et  ?', $result['content']);
        self::assertSame([
            ['id' => 1, 'title' => 'Guide A', 'url' => 'https://a.example/guide'],
            ['id' => 2, 'title' => 'Forum B', 'url' => 'https://b.example/forum'],
            ['id' => 3, 'title' => 'Actu C', 'url' => 'https://c.example/actu'],
            ['id' => 4, 'title' => 'Test D', 'url' => 'https://d.example/test'],
            ['id' => 5, 'title' => 'Officiel E', 'url' => 'https://e.example/officiel'],
        ], $result['sources']);

        // Étapes : intro Investigation, consultation des conversations passées
        // (décision muette ici), deux tours complets, synthèse finale.
        $stages = array_values(array_map(
            static fn (array $e): array => [$e[1]['stage'], $e[1]['message']],
            array_filter($events, static fn (array $e): bool => $e[0] === 'stage'),
        ));
        self::assertSame([
            ['planning', 'Investigation : recherche multi-tours à haute fiabilité — comptez plusieurs minutes…'],
            ['memory', 'Consultation des conversations passées…'],
            ['search', 'Tour 1/4 : recherche web (3 requête(s))…'],
            ['reading', 'Tour 1/4 : lecture des pages trouvées…'],
            ['assessment', 'Tour 1/4 : évaluation des éléments collectés…'],
            ['search', 'Tour 2/4 : recherche web (3 requête(s))…'],
            ['reading', 'Tour 2/4 : lecture des pages trouvées…'],
            ['assessment', 'Tour 2/4 : évaluation des éléments collectés…'],
            ['synthesis', 'Synthèse finale à haute fiabilité…'],
        ], $stages);

        // Liens consultés émis dès la sortie de SearXNG, tour par tour, avec la
        // numérotation cumulée des sources.
        $links = array_values(array_map(
            static fn (array $e): array => array_column($e[1]['links'], 'url'),
            array_filter($events, static fn (array $e): bool => $e[0] === 'links'),
        ));
        self::assertSame([
            ['https://a.example/guide', 'https://b.example/forum', 'https://c.example/actu'],
            ['https://d.example/test', 'https://e.example/officiel'],
        ], $links);
        $ids = array_column(
            array_values(array_filter($events, static fn (array $e): bool => $e[0] === 'links'))[1][1]['links'],
            'id',
        );
        self::assertSame([4, 5], $ids);

        // Tokens de la synthèse finale émis.
        self::assertSame(['Réponse fiable ', 'citée [1] et [9] ?'], array_map(
            static fn (array $e): string => $e[1]['text'],
            array_values(array_filter($events, static fn (array $e): bool => $e[0] === 'token')),
        ));

        // Tour 2 : le recoupement porte sur des angles dérivés de la question
        // (point d'interrogation retiré), pas sur les requêtes du tour 1.
        $searches = array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        self::assertCount(6, $searches);
        self::assertSame([
            'Comparatif fiabilité des chauffe-eaux thermodynamiques en 2026 test comparatif',
            'Comparatif fiabilité des chauffe-eaux thermodynamiques en 2026 avis et pannes constatées',
            'Comparatif fiabilité des chauffe-eaux thermodynamiques en 2026 données officielles',
        ], array_map(static function (array $request): string {
            parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $query);

            return (string) ($query['q'] ?? '');
        }, array_slice($searches, 3)));

        // Requêtes middleware : planification sur le profil fast, évaluations et
        // synthèse sur le profil research.
        $chatBodies = array_map(
            static fn (array $r): array => json_decode((string) $r['options']['body'], true),
            array_values(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions'))),
        );
        self::assertCount(4, $chatBodies);
        self::assertSame('fast', $chatBodies[0]['level']);
        self::assertSame('research', $chatBodies[1]['level']);
        self::assertSame('research', $chatBodies[2]['level']);
        self::assertSame('research', $chatBodies[3]['level']);
        self::assertTrue($chatBodies[3]['stream']);
    }

    public function testInvestigationLoopsDeduplicatesSourcesAcrossTurns(): void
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
    }

    public function testInvestigationAsksUserWhenInformationIsMissing(): void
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

    public function testInvalidAssessmentJsonFallsBackToAnsweringAfterMinimumTurns(): void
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
            // évaluation illisible : repli « answer », mais le tour minimal
            // impose quand même le recoupement
            $this->chatResponse('Je pense que les sources suffisent (pas de JSON).'),
            // tour 2 : les trois angles ne renvoient que la source déjà connue
            $this->searchResponse([
                ['title' => 'Guide A', 'url' => 'https://a.example/guide', 'content' => 'Extrait A', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([
                ['title' => 'Guide A (bis)', 'url' => 'https://a.example/guide', 'content' => 'déjà vu', 'engine' => 'duckduckgo'],
            ]),
            $this->searchResponse([
                ['title' => 'Guide A (ter)', 'url' => 'https://a.example/guide', 'content' => 'déjà vu', 'engine' => 'duckduckgo'],
            ]),
            // tour 2 : toujours aucun JSON exploitable → synthèse finale
            $this->chatResponse('Toujours pas de JSON.'),
            $this->streamResponse(['Réponse malgré tout.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        self::assertSame('Réponse malgré tout.', $result['content']);
        // Planification + 2 évaluations (une par tour) + synthèse : la boucle
        // s'arrête au tour minimal, pas avant.
        $chatCount = count(array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/v1/chat/completions')));
        self::assertSame(4, $chatCount);
        // 2 recherches au tour 1, 3 au tour 2 (aucune source nouvelle : pas d'extraction supplémentaire).
        self::assertCount(5, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/search')));
        self::assertCount(1, array_filter($requests, static fn (array $r): bool => str_contains($r['url'], '/extract')));
    }

    /**
     * Le plafond par tour empêche le tour 1 de consommer tout le budget de
     * sources : le recoupement dispose encore de place.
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
            $this->chatResponse('{"decision": "answer", "reason": "suffisant"}'),
            $this->streamResponse(['Réponse.']),
        ];
        $http = $this->httpMock($requests, $responses);
        $service = $this->service($http, $messagesRepo, $keyValues);

        $result = $service->runWithEvents($assistantMessage, static function (): void {});

        // 12 résultats au tour 1 : plafonnés à 8 ; 8 de plus au tour 2 → 16
        // sources cumulées, sous le budget total (20) et sans rejet du tour 2.
        self::assertCount(16, $result['sources']);
        self::assertSame(range(1, 16), array_column($result['sources'], 'id'));
        self::assertSame('https://n1.example', $result['sources'][0]['url']);
        self::assertSame('https://n20.example', $result['sources'][15]['url']);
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
            // tour minimal imposé : les trois angles ne ramènent que S1
            $this->searchResponse([['title' => 'S1', 'url' => 'https://s1.example', 'content' => 'x', 'engine' => 'duckduckgo']]),
            $this->searchResponse([['title' => 'S1 (bis)', 'url' => 'https://s1.example', 'content' => 'x', 'engine' => 'duckduckgo']]),
            $this->searchResponse([['title' => 'S1 (ter)', 'url' => 'https://s1.example', 'content' => 'x', 'engine' => 'duckduckgo']]),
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
        self::assertStringNotContainsString('{max_next_queries}', $assessment);
        self::assertStringContainsString(
            'Tour de recherche en cours : 1 (nombre minimal de tours imposé : 2)',
            $assessment,
            '{turn} et {min_turns} substitués au tour 1.',
        );
        self::assertStringContainsString(
            'Tour de recherche en cours : 2 (nombre minimal de tours imposé : 2)',
            $chatBodies[2]['messages'][0]['content'],
            '{turn} suit le tour en cours.',
        );
        self::assertStringNotContainsString('{turn}', $assessment);
        self::assertStringNotContainsString('{min_turns}', $assessment);

        // Synthèse : prompt figé, {preferred_sources} substitué.
        $synthesis = $chatBodies[3]['messages'][0]['content'];
        self::assertStringStartsWith('Tu es un assistant de recherche web de haute fiabilité.', $synthesis);
        self::assertStringContainsString('wikipedia.org, reddit.com', $synthesis);
        self::assertStringNotContainsString('{preferred_sources}', $synthesis);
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

}
