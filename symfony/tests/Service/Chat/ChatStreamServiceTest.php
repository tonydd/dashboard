<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageLevel;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Service\Chat\ChatStreamService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ChatStreamServiceTest extends KernelTestCase
{
    public function testGenerateEmitsStagesTokensAndDoneThenPersists(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode(['results' => [
                    ['title' => 'Doc A', 'url' => 'https://a.example', 'content' => 'extrait A'],
                ]]));
            }
            if (str_contains($url, '/extract')) {
                return new MockResponse(json_encode(['extracts' => []]));
            }
            $body = json_decode((string) ($options['body'] ?? ''), true);
            if (($body['stream'] ?? false) !== true) {
                return new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries":["q"]}']]]]));
            }

            return new MockResponse([
                "data: {\"choices\":[{\"delta\":{\"content\":\"Bonjour\"}}]}\n\n",
                "data: {\"choices\":[{\"delta\":{\"content\":\" le monde\"}}]}\n\ndata: [DONE]\n\n",
            ], ['response_headers' => ['Content-Type' => 'text/event-stream']]);
        });
        self::getContainer()->set(HttpClientInterface::class, $http);

        $user = $this->createUser($em, 'stream-ok-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream');
            $userMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::User)
                ->setContent('Salut')
                ->setStatus(ChatMessageStatus::Done);
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setStatus(ChatMessageStatus::Pending);
            $em->persist($conversation);
            $em->persist($userMessage);
            $em->persist($assistant);
            $em->flush();

            $service = self::getContainer()->get(ChatStreamService::class);
            $events = [];
            $emit = static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            };
            $service->generate($assistant, $emit);

            $names = array_column($events, 0);
            self::assertSame('created', $names[0]);
            self::assertSame($assistant->getId(), $events[0][1]['messageId']);
            $stages = array_values(array_map(
                static fn ($e) => $e[1]['stage'],
                array_filter($events, static fn ($e) => $e[0] === 'stage'),
            ));
            // Mode local (niveau par défaut) : chaque tour comporte une évaluation.
            self::assertSame(['planning', 'search', 'reading', 'assessment', 'synthesis'], $stages);

            // Chaque étape porte un ETA du temps restant, calculé par le service
            // (durées observées du profil + génération attendue).
            foreach (array_filter($events, static fn ($e) => $e[0] === 'stage') as $stage) {
                self::assertIsInt($stage[1]['eta_seconds']);
                self::assertGreaterThanOrEqual(0, $stage[1]['eta_seconds']);
            }

            // Liens consultés émis après la lecture des pages (extraits enrichis),
            // avant l'évaluation suivante.
            $links = [];
            $linkPosition = null;
            $stagePositions = [];
            foreach ($events as $index => [$event, $payload]) {
                if ($event === 'links') {
                    $links[] = $payload['links'];
                    $linkPosition = $index;
                } elseif ($event === 'stage') {
                    $stagePositions[$payload['stage']] ??= $index;
                }
            }
            self::assertSame([[['id' => 1, 'title' => 'Doc A', 'url' => 'https://a.example']]], $links);
            self::assertNotNull($linkPosition);
            self::assertGreaterThan($stagePositions['search'], $linkPosition);
            self::assertGreaterThan($stagePositions['reading'], $linkPosition);
            self::assertLessThan($stagePositions['assessment'], $linkPosition);

            $tokens = array_values(array_filter($events, static fn ($e) => $e[0] === 'token'));
            self::assertCount(2, $tokens);
            self::assertSame('Bonjour', $tokens[0][1]['text']);
            self::assertSame(' le monde', $tokens[1][1]['text']);
            foreach ($tokens as $token) {
                self::assertGreaterThanOrEqual(35, $token[1]['progress']);
                // Deux jetons seulement : le débit appris du profil (défaut tant
                // qu'aucune mesure n'existe) fournit quand même une ETA, au lieu
                // de laisser l'affichage sans estimation.
                self::assertIsInt($token[1]['eta_seconds']);
                self::assertGreaterThan(0, $token[1]['eta_seconds']);
                self::assertArrayHasKey('tokens_estimated', $token[1]);
            }

            $done = end($events);
            self::assertSame('done', $done[0]);
            self::assertSame('Bonjour le monde', $done[1]['content']);
            self::assertEquals([['id' => 1, 'title' => 'Doc A', 'url' => 'https://a.example']], $done[1]['sources']);

            $em->clear();
            $stored = $em->find(ChatMessage::class, $assistant->getId());
            self::assertSame(ChatMessageStatus::Done, $stored->getStatus());
            self::assertSame('Bonjour le monde', $stored->getContent());
            self::assertEquals([['id' => 1, 'title' => 'Doc A', 'url' => 'https://a.example']], $stored->getSources());
            self::assertNotNull($stored->getStartedAt());
            self::assertNotNull($stored->getFinishedAt());
        } finally {
            $this->removeUser($em, $user);
        }
    }

    /*
     * L'annulation pendant un appel NON streamé (planification, évaluation) ne
     * peut pas être couverte ici : elle repose sur `HttpClientInterface::stream($response, $timeout, false)`,
     * dont le troisième argument est ignoré par MockHttpClient (2 paramètres), qui
     * lève donc sur expiration au lieu de rendre un morceau de timeout. Le
     * comportement est couvert côté client par ChatMiddlewareClientTest (sonde
     * armée -> ChatGenerationStopped) et vérifié en conditions réelles contre le
     * middleware (voir docs/API_BACKEND.md, règle « stop »).
     */

    public function testGenerateWaitsWhenMiddlewareIsUnavailable(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode(['results' => []]));
            }

            return new MockResponse('{"detail":"indisponible"}', ['http_code' => 503]);
        });
        self::getContainer()->set(HttpClientInterface::class, $http);

        $user = $this->createUser($em, 'stream-wait-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream wait');
            $userMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::User)
                ->setContent('Salut')
                ->setStatus(ChatMessageStatus::Done);
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setMode('local')
                ->setStatus(ChatMessageStatus::Pending);
            $em->persist($conversation);
            $em->persist($userMessage);
            $em->persist($assistant);
            $em->flush();

            $service = self::getContainer()->get(ChatStreamService::class);
            $events = [];
            $emit = static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            };
            $status = $service->generate($assistant, $emit, true);

            self::assertSame(ChatMessageStatus::Waiting, $status);
            $last = end($events);
            self::assertSame('waiting', $last[0]);
            self::assertSame(ChatStreamService::WAITING_MESSAGE, $last[1]['message']);
            self::assertSame($assistant->getId(), $last[1]['messageId']);

            $em->clear();
            $stored = $em->find(ChatMessage::class, $assistant->getId());
            self::assertSame(ChatMessageStatus::Waiting, $stored->getStatus());
            self::assertSame(ChatStreamService::WAITING_MESSAGE, $stored->getError());
            // Pas de fin : la génération sera relancée automatiquement.
            self::assertNull($stored->getFinishedAt());
        } finally {
            $this->removeUser($em, $user);
        }
    }

    public function testGenerateFailsDefinitivelyWhenRetryBudgetIsExhausted(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            return new MockResponse('{"detail":"indisponible"}', ['http_code' => 503]);
        });
        self::getContainer()->set(HttpClientInterface::class, $http);

        $user = $this->createUser($em, 'stream-budget-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream budget');
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setMode('local')
                ->setStatus(ChatMessageStatus::Pending);
            $em->persist($conversation);
            $em->persist($assistant);
            $em->flush();

            $service = self::getContainer()->get(ChatStreamService::class);
            $events = [];
            $emit = static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            };
            $status = $service->generate($assistant, $emit, false);

            self::assertSame(ChatMessageStatus::Error, $status);
            $last = end($events);
            self::assertSame('error', $last[0]);
            self::assertStringContainsString('plusieurs tentatives', $last[1]['message']);

            $em->clear();
            $stored = $em->find(ChatMessage::class, $assistant->getId());
            self::assertSame(ChatMessageStatus::Error, $stored->getStatus());
            self::assertNotNull($stored->getFinishedAt());
        } finally {
            $this->removeUser($em, $user);
        }
    }

    public function testLocalLevelRoutesToLocalPipelineWithNoticeAfterCreated(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode(['results' => [
                    ['title' => 'Doc A', 'url' => 'https://a.example', 'content' => 'extrait A'],
                ]]));
            }
            if (str_contains($url, '/extract')) {
                return new MockResponse(json_encode(['extracts' => []]));
            }
            $body = json_decode((string) ($options['body'] ?? ''), true);
            if (($body['stream'] ?? false) !== true) {
                // Planification (profil fast) puis évaluation (niveau local).
                if (($body['level'] ?? null) === 'fast') {
                    return new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries":["q"]}']]]]));
                }

                return new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"decision": "answer", "reason": "ok"}']]]]));
            }

            return new MockResponse(
                "data: ".json_encode(['choices' => [['delta' => ['content' => 'Réponse locale ']]]])."\n\n"
                ."data: ".json_encode(['choices' => [['delta' => ['content' => 'fiable [1].']]]])."\n\n"
                ."data: [DONE]\n\n",
                ['response_headers' => ['Content-Type' => 'text/event-stream']],
            );
        });
        self::getContainer()->set(HttpClientInterface::class, $http);

        $user = $this->createUser($em, 'stream-local-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream local');
            $userMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::User)
                ->setContent('Question complexe')
                ->setMode('local')
                ->setLevel(ChatMessageLevel::Local)
                ->setStatus(ChatMessageStatus::Done);
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setMode('local')
                ->setLevel(ChatMessageLevel::Local)
                ->setStatus(ChatMessageStatus::Pending);
            $em->persist($conversation);
            $em->persist($userMessage);
            $em->persist($assistant);
            $em->flush();

            $service = self::getContainer()->get(ChatStreamService::class);
            $events = [];
            $emit = static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            };
            $service->generate($assistant, $emit);

            // Accusé de réception immédiat : « notice » juste après « created »,
            // avant tout appel au modèle (aucun « stage » avant).
            $names = array_column($events, 0);
            self::assertSame('created', $names[0]);
            self::assertSame('notice', $names[1]);
            self::assertSame(ChatStreamService::NOTICE_LOCAL, $events[1][1]['message']);

            $stages = array_values(array_map(
                static fn (array $e): string => $e[1]['message'],
                array_filter($events, static fn (array $e): bool => $e[0] === 'stage'),
            ));
            // Pipeline local : intro, tour 1 (ici aucune source nouvelle,
            // l'évaluation conclut), synthèse finale.
            self::assertStringContainsString('Mode local : recherche approfondie', $stages[0]);
            self::assertStringContainsString('Tour 1/4', $stages[1]);
            self::assertStringContainsString('évaluation des éléments collectés', $stages[3]);
            self::assertStringContainsString('Synthèse finale', $stages[4]);

            $done = end($events);
            self::assertSame('done', $done[0]);
            self::assertSame('Réponse locale fiable [1].', $done[1]['content']);

            $em->clear();
            $stored = $em->find(ChatMessage::class, $assistant->getId());
            self::assertSame(ChatMessageStatus::Done, $stored->getStatus());
            self::assertSame('Réponse locale fiable [1].', $stored->getContent());
        } finally {
            $this->removeUser($em, $user);
        }
    }

    /**
     * Le niveau historique Investigation (recherche, replay) reste routé vers
     * le pipeline de recherche legacy, sans accusé de réception « notice ».
     */
    /**
     * Annulation en pleine synthèse streamée : le statut Stopped est posé en
     * base par un autre processus au 6ᵉ jeton, le worker doit interrompre le
     * flux, conserver le texte partiel et publier « stopped ».
     */
    public function testGenerateStopsWhenUserCancelsMidStream(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $user = $this->createUser($em, 'stream-stop-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stop');
            $userMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::User)
                ->setContent('Combien de tours de recherche ?')
                ->setMode('local')
                ->setLevel(ChatMessageLevel::Standard)
                ->setStatus(ChatMessageStatus::Done);
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setMode('local')
                ->setLevel(ChatMessageLevel::Standard)
                ->setStatus(ChatMessageStatus::Pending);
            $em->persist($conversation);
            $em->persist($userMessage);
            $em->persist($assistant);
            $em->flush();
            $assistantId = $assistant->getId();

            // La planification est lue en flux elle aussi (c'est ce qui permet
            // de l'interrompre) : le premier appel LLM rend donc son JSON en
            // SSE. Le flux de synthèse, lui, émet 40 jetons ; au 6ᵉ, le
            // « processus de stop » pose le statut stopped en base.
            $llmCalls = 0;
            $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($em, $assistantId, &$llmCalls): MockResponse {
                if (str_contains($url, '/search')) {
                    return new MockResponse(json_encode(['results' => []]));
                }
                if (str_contains($url, '/extract')) {
                    return new MockResponse(json_encode(['extracts' => []]));
                }
                if (++$llmCalls === 1) {
                    $planning = (static function () {
                        foreach (['{"queries":', '["q"],', '"shopping":[]}'] as $piece) {
                            yield 'data: '.json_encode(['choices' => [['delta' => ['content' => $piece]]]])."\n\n";
                        }
                        yield "data: [DONE]\n\n";
                    })();

                    return new MockResponse($planning, ['response_headers' => ['Content-Type' => 'text/event-stream']]);
                }
                $stream = (static function () use ($em, $assistantId) {
                    for ($i = 1; $i <= 40; ++$i) {
                        if ($i === 6) {
                            $em->getConnection()->executeStatement(
                                'UPDATE chat_message SET status = ? WHERE id = ?',
                                ['stopped', $assistantId],
                            );
                        }
                        yield 'data: '.json_encode(['choices' => [['delta' => ['content' => 'mot'.$i.' ']]]])."\n\n";
                    }
                    yield "data: [DONE]\n\n";
                })();

                return new MockResponse($stream, ['response_headers' => ['Content-Type' => 'text/event-stream']]);
            });
            self::getContainer()->set(HttpClientInterface::class, $http);

            $service = self::getContainer()->get(ChatStreamService::class);
            $events = [];
            $emit = static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            };
            $status = $service->generate($assistant, $emit);

            self::assertSame(ChatMessageStatus::Stopped, $status);
            $names = array_column($events, 0);
            self::assertNotContains('done', $names, 'Une génération arrêtée ne se termine pas en done.');
            self::assertNotContains('error', $names, "Une annulation n'est pas une erreur.");
            $tokens = array_values(array_filter($events, static fn (array $e): bool => $e[0] === 'token'));
            self::assertGreaterThan(5, count($tokens), 'Le texte partiel est conservé.');
            self::assertSame(ChatMessageStatus::Stopped, $assistant->getStatus());
            self::assertNotSame('', (string) $assistant->getContent(), 'Le texte partiel est persisté.');
        } finally {
            $this->removeUser($em, $user);
        }
    }

    public function testInvestigationLevelRoutesToTheLegacyResearchPipeline(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode(['results' => [
                    ['title' => 'Doc A', 'url' => 'https://a.example', 'content' => 'extrait A'],
                ]]));
            }
            if (str_contains($url, '/extract')) {
                return new MockResponse(json_encode(['extracts' => []]));
            }
            $body = json_decode((string) ($options['body'] ?? ''), true);
            if (($body['stream'] ?? false) !== true) {
                return new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries":["q"]}']]]]));
            }

            return new MockResponse(
                "data: ".json_encode(['choices' => [['delta' => ['content' => 'Réponse investigation ']]]])."\n\n"
                ."data: ".json_encode(['choices' => [['delta' => ['content' => 'fiable [1].']]]])."\n\n"
                ."data: [DONE]\n\n",
                ['response_headers' => ['Content-Type' => 'text/event-stream']],
            );
        });
        self::getContainer()->set(HttpClientInterface::class, $http);

        $user = $this->createUser($em, 'stream-invest-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream investigation');
            $userMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::User)
                ->setContent('Question complexe')
                ->setMode('local')
                ->setLevel(ChatMessageLevel::Investigation)
                ->setStatus(ChatMessageStatus::Done);
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setMode('local')
                ->setLevel(ChatMessageLevel::Investigation)
                ->setStatus(ChatMessageStatus::Pending);
            $em->persist($conversation);
            $em->persist($userMessage);
            $em->persist($assistant);
            $em->flush();

            $service = self::getContainer()->get(ChatStreamService::class);
            $events = [];
            $emit = static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            };
            $service->generate($assistant, $emit);

            // Niveau legacy : pas d'accusé de réception « notice ».
            self::assertNotContains('notice', array_column($events, 0));

            $stages = array_values(array_map(
                static fn (array $e): string => $e[1]['message'],
                array_filter($events, static fn (array $e): bool => $e[0] === 'stage'),
            ));
            // Pipeline de recherche legacy : pas de tour ni d'évaluation.
            self::assertSame(['planning', 'search', 'reading', 'synthesis'], array_values(array_map(
                static fn (array $e): string => $e[1]['stage'],
                array_filter($events, static fn (array $e): bool => $e[0] === 'stage'),
            )));
            self::assertStringContainsString('Planification des requêtes', $stages[0]);
            self::assertStringContainsString('Analyse des sources', $stages[3]);

            $done = end($events);
            self::assertSame('done', $done[0]);
            self::assertSame('Réponse investigation fiable [1].', $done[1]['content']);
        } finally {
            $this->removeUser($em, $user);
        }
    }

    /**
     * Accusé de réception des modes lents : « notice » émis une seule fois,
     * immédiatement après « created » (NOTICE_LOCAL pour le niveau local,
     * NOTICE_ASSISTANT pour l'assistant) et jamais en mode pro.
     */
    public function testNoticeEventIsEmittedOnceRightAfterCreatedForSlowModesOnly(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode(['results' => []]));
            }

            return new MockResponse('{"detail":"indisponible"}', ['http_code' => 503]);
        });
        self::getContainer()->set(HttpClientInterface::class, $http);

        $user = $this->createUser($em, 'stream-notice-');
        $assistantOf = static function (ChatMessageLevel $level) use ($em, $user): ChatMessage {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream notice '.$level->value);
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setMode('local')
                ->setLevel($level)
                ->setStatus(ChatMessageStatus::Pending);
            $em->persist($conversation);
            $em->persist($assistant);
            $em->flush();

            return $assistant;
        };

        $service = self::getContainer()->get(ChatStreamService::class);
        $run = static function (ChatMessage $assistant) use ($service): array {
            $events = [];
            $service->generate($assistant, static function (string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            });

            return $events;
        };

        $proConversation = (new ChatConversation())->setUser($user)->setTitle('Stream notice pro');
        $proAssistant = (new ChatMessage())
            ->setConversation($proConversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setContent('')
            ->setMode('pro')
            ->setStatus(ChatMessageStatus::Pending);
        $em->persist($proConversation);
        $em->persist($proAssistant);
        $em->flush();

        try {
            // Mode local : created → notice (NOTICE_LOCAL), puis les étapes du
            // pipeline jusqu'à la mise en attente du modèle occupé.
            $localEvents = $run($assistantOf(ChatMessageLevel::Local));
            $localNames = array_column($localEvents, 0);
            self::assertSame(['created', 'notice'], array_slice($localNames, 0, 2));
            self::assertSame(1, count(array_keys($localNames, 'notice', true)), 'Un seul accusé de réception.');
            self::assertSame('waiting', end($localNames));
            self::assertSame(ChatStreamService::NOTICE_LOCAL, $localEvents[1][1]['message']);

            // Mode assistant : created → notice (NOTICE_ASSISTANT), puis le
            // pipeline jusqu'à la mise en attente du modèle occupé.
            $assistantEvents = $run($assistantOf(ChatMessageLevel::Assistant));
            $assistantNames = array_column($assistantEvents, 0);
            self::assertSame(['created', 'notice'], array_slice($assistantNames, 0, 2));
            self::assertSame(1, count(array_keys($assistantNames, 'notice', true)), 'Un seul accusé de réception.');
            self::assertSame(ChatStreamService::NOTICE_ASSISTANT, $assistantEvents[1][1]['message']);

            // Mode pro : aucun accusé de réception (réponse rapide).
            $proEvents = $run($proAssistant);
            self::assertNotContains('notice', array_column($proEvents, 0), "Le mode pro rapide n'émet pas d'accusé de réception.");
        } finally {
            $this->removeUser($em, $user);
        }
    }

    private function createUser(EntityManagerInterface $em, string $prefix): DashboardUser
    {
        $user = (new DashboardUser($prefix.bin2hex(random_bytes(6))))->setPassword('unused');
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function removeUser(EntityManagerInterface $em, DashboardUser $user): void
    {
        $em->clear();
        $stored = $em->getRepository(DashboardUser::class)->find($user->getId());
        if ($stored !== null) {
            $em->remove($stored);
            $em->flush();
        }
    }
}
