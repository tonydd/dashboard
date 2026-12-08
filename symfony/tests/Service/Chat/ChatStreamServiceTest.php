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
            $body = json_decode((string) $options['body'], true);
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
            self::assertSame(['planning', 'search', 'reading', 'synthesis'], $stages);

            // Chaque étape porte un ETA du temps restant, calculé par le service
            // (durées observées du profil + génération attendue).
            foreach (array_filter($events, static fn ($e) => $e[0] === 'stage') as $stage) {
                self::assertIsInt($stage[1]['eta_seconds']);
                self::assertGreaterThanOrEqual(0, $stage[1]['eta_seconds']);
            }

            // Liens consultés émis dès la sortie de SearXNG : entre l'étape de
            // recherche et celle de lecture des pages.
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
            self::assertLessThan($stagePositions['reading'], $linkPosition);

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

    /**
     * Annulation (bouton Stop) en plein flux de tokens : l'endpoint pose le
     * statut stopped en base (simulé ici par un UPDATE direct, comme le
     * ferait l'autre processus), la boucle d'événements le détecte à son
     * prochain point d'émission, conserve le texte partiel et termine le
     * message en stopped — jamais en error.
     */
    public function testGenerateStopsWhenUserCancelsMidStream(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $user = $this->createUser($em, 'stream-stop-');
        try {
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream stop');
            $userMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::User)
                ->setContent('Salut')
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

            // Le flux de synthèse émet 40 tokens ; au 6e, le « processus de
            // stop » pose le statut stopped en base.
            $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($em, $assistantId): MockResponse {
                if (str_contains($url, '/search')) {
                    return new MockResponse(json_encode(['results' => []]));
                }
                if (str_contains($url, '/extract')) {
                    return new MockResponse(json_encode(['extracts' => []]));
                }
                $body = json_decode((string) $options['body'], true);
                if (($body['stream'] ?? false) !== true) {
                    return new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries":["q"],"shopping":[]}']]]]));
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
            self::assertNotContains('error', $names, 'Une annulation n\'est pas une erreur.');
            $tokens = array_values(array_filter($events, static fn ($e) => $e[0] === 'token'));
            self::assertGreaterThan(5, count($tokens), 'Le texte partiel est conservé.');
            self::assertLessThan(40, count($tokens), 'La génération s\'arrête avant la fin du flux.');
            $last = end($events);
            self::assertSame('stopped', $last[0]);
            self::assertSame('Génération arrêtée.', $last[1]['message']);
            $expectedPartial = implode('', array_map(static fn (array $e): string => $e[1]['text'], $tokens));
            self::assertSame($expectedPartial, $last[1]['content']);

            $em->clear();
            $stored = $em->find(ChatMessage::class, $assistantId);
            self::assertSame(ChatMessageStatus::Stopped, $stored->getStatus());
            self::assertSame($expectedPartial, $stored->getContent());
            self::assertNotNull($stored->getFinishedAt());
        } finally {
            $this->removeUser($em, $user);
        }
    }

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

    public function testInvestigationLevelRoutesToTheInvestigationPipeline(): void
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
            $body = json_decode((string) $options['body'], true);
            if (($body['stream'] ?? false) !== true) {
                // Planification (profil fast) puis évaluation (profil research).
                if (($body['level'] ?? null) === 'fast') {
                    return new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries":["q"]}']]]]));
                }

                return new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"decision": "answer", "reason": "ok"}']]]]));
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

            $stages = array_values(array_map(
                static fn (array $e): string => $e[1]['message'],
                array_filter($events, static fn (array $e): bool => $e[0] === 'stage'),
            ));
            // Pipeline Investigation : intro, tour 1, tour de recoupement imposé
            // (le tour 1 ne peut pas conclure ; ici aucune source nouvelle),
            // évaluation, synthèse finale.
            self::assertStringContainsString('Investigation : recherche multi-tours', $stages[0]);
            // Consultation des conversations passées : décision sans consultation ici.
            self::assertStringContainsString('Consultation des conversations passées', $stages[1]);
            self::assertStringContainsString('Tour 1/4', $stages[2]);
            self::assertStringContainsString('évaluation des éléments collectés', $stages[4]);
            self::assertStringContainsString('Tour 2/4 : recherche web', $stages[5]);
            self::assertStringContainsString('évaluation des éléments collectés', $stages[6]);
            self::assertStringContainsString('Synthèse finale', $stages[7]);

            $done = end($events);
            self::assertSame('done', $done[0]);
            self::assertSame('Réponse investigation fiable [1].', $done[1]['content']);

            $em->clear();
            $stored = $em->find(ChatMessage::class, $assistant->getId());
            self::assertSame(ChatMessageStatus::Done, $stored->getStatus());
            self::assertSame('Réponse investigation fiable [1].', $stored->getContent());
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
