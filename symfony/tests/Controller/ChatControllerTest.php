<?php

namespace App\Tests\Controller;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Enum\KeyValueKey;
use App\Message\GenerateChatReply;
use App\Repository\ChatConversationRepository;
use App\Repository\ChatMessageRepository;
use App\Repository\KeyValueRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ChatControllerTest extends WebTestCase
{
    public function testAnonymousIsRejected(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/chat/conversations');
        self::assertResponseStatusCodeSame(401);
        $client->request('POST', '/api/chat/conversations', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(401);
        $client->request('GET', '/api/chat/quota');
        self::assertResponseStatusCodeSame(401);
        $client->request('PATCH', '/api/chat/conversations/1/archive', server: ['CONTENT_TYPE' => 'application/json'], content: '{"archived":true}');
        self::assertResponseStatusCodeSame(401);
        $client->request('POST', '/api/chat/conversations/1/messages/stream', server: ['CONTENT_TYPE' => 'application/json'], content: '{"content":"Salut"}');
        self::assertResponseStatusCodeSame(401);
        $client->request('POST', '/api/chat/conversations/1/messages/2/retry');
        self::assertResponseStatusCodeSame(401);
        $client->request('POST', '/api/chat/similar-conversations', server: ['CONTENT_TYPE' => 'application/json'], content: '{"content":"Salut"}');
        self::assertResponseStatusCodeSame(401);
        $client->request('DELETE', '/api/chat/conversations/1');
        self::assertResponseStatusCodeSame(401);
    }

    public function testCreateConversationReturns201(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-create-');
        try {
            $client->loginUser($user);
            $client->request('POST', '/api/chat/conversations', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['title' => 'Ma discussion']));
            self::assertResponseStatusCodeSame(201);
            $body = json_decode($client->getResponse()->getContent(), true);
            self::assertSame('Ma discussion', $body['title']);
            self::assertFalse($body['archived']);
            self::assertNotNull($body['id']);
            self::assertNotNull($body['createdAt']);

            // Sans titre : valeur par défaut
            $client->request('POST', '/api/chat/conversations', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
            self::assertResponseStatusCodeSame(201);
            self::assertSame('Nouvelle conversation', json_decode($client->getResponse()->getContent(), true)['title']);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testConversationListIsScopedToUser(): void
    {
        $client = static::createClient();
        $userA = $this->createUser('chat-scope-a-');
        $userB = $this->createUser('chat-scope-b-');
        try {
            $em = $this->manager();
            $convA = (new ChatConversation())->setUser($userA)->setTitle('Conv A');
            $convB = (new ChatConversation())->setUser($userB)->setTitle('Conv B');
            $archivedA = (new ChatConversation())->setUser($userA)->setTitle('Archivée A')->setArchived(true);
            $em->persist($convA);
            $em->persist($convB);
            $em->persist($archivedA);
            $em->flush();

            $client->loginUser($userA);
            $client->request('GET', '/api/chat/conversations');
            self::assertResponseIsSuccessful();
            $titles = array_column(json_decode($client->getResponse()->getContent(), true)['conversations'], 'title');
            self::assertContains('Conv A', $titles);
            self::assertNotContains('Conv B', $titles);
            self::assertNotContains('Archivée A', $titles);

            $client->request('GET', '/api/chat/conversations?archived=1');
            $titles = array_column(json_decode($client->getResponse()->getContent(), true)['conversations'], 'title');
            self::assertSame(['Archivée A'], $titles);
        } finally {
            $this->removeUser($userA);
            $this->removeUser($userB);
        }
    }

    public function testShowConversationWithMessages(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-show-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Détail');
            $em->persist($conversation);
            $m1 = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Bonjour')->setStatus(ChatMessageStatus::Done);
            $m2 = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('Salut !')->setStatus(ChatMessageStatus::Done);
            $em->persist($m1);
            $em->persist($m2);
            $em->flush();
            $id = $conversation->getId();

            $client->loginUser($user);
            $client->request('GET', "/api/chat/conversations/{$id}");
            self::assertResponseIsSuccessful();
            $body = json_decode($client->getResponse()->getContent(), true);
            self::assertSame('Détail', $body['title']);
            self::assertCount(2, $body['messages']);
            self::assertSame('user', $body['messages'][0]['role']);
            self::assertSame('assistant', $body['messages'][1]['role']);
            self::assertSame('Salut !', $body['messages'][1]['content']);
            self::assertArrayNotHasKey('summary', $body['messages'][0]);
            self::assertArrayNotHasKey('keywords', $body['messages'][0]);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testPostMessageCreatesPendingAssistantAndDispatches(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-post-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user);
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();

            $bus = $this->createMock(MessageBusInterface::class);
            $bus->expects(self::once())
                ->method('dispatch')
                ->with(self::callback(fn ($message) => $message instanceof GenerateChatReply && $message->chatMessageId > 0))
                ->willReturn(new Envelope(new \stdClass()));
            static::getContainer()->set(MessageBusInterface::class, $bus);

            $client->loginUser($user);
            $client->request('POST', "/api/chat/conversations/{$id}/messages", server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['content' => 'Quelle heure est-il ?', 'mode' => 'local']));
            self::assertResponseStatusCodeSame(202);
            $body = json_decode($client->getResponse()->getContent(), true);
            self::assertSame('pending', $body['status']);
            self::assertNotNull($body['messageId']);

            $em->clear();
            $messages = static::getContainer()->get(ChatMessageRepository::class)->findByConversationOrdered($conversation);
            self::assertCount(2, $messages);
            self::assertSame(ChatMessageRole::User, $messages[0]->getRole());
            self::assertSame(ChatMessageRole::Assistant, $messages[1]->getRole());
            self::assertSame(ChatMessageStatus::Pending, $messages[1]->getStatus());
            self::assertSame('local', $messages[1]->getMode());
            self::assertSame($body['messageId'], $messages[1]->getId());
        } finally {
            $this->removeUser($user);
        }
    }

    public function testPostMessageValidatesContentAndMode(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-valid-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user);
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();
            $server = ['CONTENT_TYPE' => 'application/json'];

            $client->loginUser($user);
            $client->request('POST', "/api/chat/conversations/{$id}/messages", server: $server, content: '{');
            self::assertResponseStatusCodeSame(400);
            $client->request('POST', "/api/chat/conversations/{$id}/messages", server: $server, content: json_encode(['content' => '']));
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', "/api/chat/conversations/{$id}/messages", server: $server, content: json_encode(['content' => str_repeat('x', 4001)]));
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', "/api/chat/conversations/{$id}/messages", server: $server, content: json_encode(['content' => 'ok', 'mode' => 'turbo']));
            self::assertResponseStatusCodeSame(422);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testPostMessageConflictWhenAssistantRunning(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-409-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user);
            $em->persist($conversation);
            $running = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setStatus(ChatMessageStatus::Running);
            $em->persist($running);
            $em->flush();
            $id = $conversation->getId();

            $client->loginUser($user);
            $client->request('POST', "/api/chat/conversations/{$id}/messages", server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['content' => 'Hello']));
            self::assertResponseStatusCodeSame(409);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testCrossUserAccessReturns404(): void
    {
        $client = static::createClient();
        $userA = $this->createUser('chat-x-a-');
        $userB = $this->createUser('chat-x-b-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($userA);
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();

            $client->loginUser($userB);
            $client->request('GET', "/api/chat/conversations/{$id}");
            self::assertResponseStatusCodeSame(404);
            $client->request('POST', "/api/chat/conversations/{$id}/messages", server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['content' => 'Hello']));
            self::assertResponseStatusCodeSame(404);
        } finally {
            $this->removeUser($userA);
            $this->removeUser($userB);
        }
    }

    public function testSimilarConversationsReturnsKeywordMatches(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-similar-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Chaudière');
            $em->persist($conversation);
            $message = (new ChatMessage())->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)->setStatus(ChatMessageStatus::Done)
                ->setContent('Réponse sur la chaudière')
                ->setSummary('La chaudière chauffe bien.')
                ->setKeywords(['chaudière', 'chauffage']);
            $em->persist($message);
            $em->flush();
            $id = $conversation->getId();

            $client->loginUser($user);
            $client->request('POST', '/api/chat/similar-conversations', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['content' => 'Comment fonctionne la chaudière ?']));
            self::assertResponseIsSuccessful();
            $body = json_decode($client->getResponse()->getContent(), true);
            self::assertCount(1, $body['conversations']);
            self::assertSame($id, $body['conversations'][0]['id']);
            self::assertSame('Chaudière', $body['conversations'][0]['title']);
            self::assertSame(1, $body['conversations'][0]['score']);
            self::assertNotFalse($body['conversations'][0]['updatedAt']);

            // Conversation courante exclue : plus aucune suggestion.
            $client->request('POST', '/api/chat/similar-conversations', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['content' => 'chaudière', 'excludeConversationId' => $id]));
            self::assertResponseIsSuccessful();
            self::assertSame([], json_decode($client->getResponse()->getContent(), true)['conversations']);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testSimilarConversationsValidatesInput(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-similar-val-');
        try {
            $client->loginUser($user);
            $client->request('POST', '/api/chat/similar-conversations', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['content' => '']));
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', '/api/chat/similar-conversations', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['content' => 'chaudière', 'excludeConversationId' => 'x']));
            self::assertResponseStatusCodeSame(422);
            $client->request('POST', '/api/chat/similar-conversations', server: ['CONTENT_TYPE' => 'application/json'], content: 'pas du json');
            self::assertResponseStatusCodeSame(400);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testQuotaReturnsProUsage(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-quota-');
        try {
            $client->loginUser($user);
            $client->request('GET', '/api/chat/quota');
            self::assertResponseIsSuccessful();
            $body = json_decode($client->getResponse()->getContent(), true);
            self::assertSame('pro', $body['mode']);
            self::assertSame(0, $body['requests']);
            self::assertSame(0, $body['inputTokens']);
            self::assertSame(0, $body['outputTokens']);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testArchiveConversationPatch(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-arch-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('À archiver');
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();
            $server = ['CONTENT_TYPE' => 'application/json'];

            $client->loginUser($user);
            $client->request('PATCH', "/api/chat/conversations/{$id}/archive", server: $server, content: '{"archived":true}');
            self::assertResponseIsSuccessful();
            self::assertTrue(json_decode($client->getResponse()->getContent(), true)['archived']);

            $client->request('PATCH', "/api/chat/conversations/{$id}/archive", server: $server, content: '{"archived":false}');
            self::assertResponseIsSuccessful();
            self::assertFalse(json_decode($client->getResponse()->getContent(), true)['archived']);

            $client->request('PATCH', "/api/chat/conversations/{$id}/archive", server: $server, content: '{');
            self::assertResponseStatusCodeSame(400);
            $client->request('PATCH', "/api/chat/conversations/{$id}/archive", server: $server, content: '{"archived":"oui"}');
            self::assertResponseStatusCodeSame(422);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testArchiveConversationCrossUserReturns404(): void
    {
        $client = static::createClient();
        $userA = $this->createUser('chat-arch-x-a-');
        $userB = $this->createUser('chat-arch-x-b-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($userA);
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();

            $client->loginUser($userB);
            $client->request('PATCH', "/api/chat/conversations/{$id}/archive", server: ['CONTENT_TYPE' => 'application/json'], content: '{"archived":true}');
            self::assertResponseStatusCodeSame(404);
        } finally {
            $this->removeUser($userA);
            $this->removeUser($userB);
        }
    }

    public function testCreatingEleventhConversationArchivesTheOldest(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-autoarch-');
        try {
            $client->loginUser($user);
            $server = ['CONTENT_TYPE' => 'application/json'];
            $firstId = null;
            for ($i = 0; $i < 11; $i++) {
                $client->request('POST', '/api/chat/conversations', server: $server, content: json_encode(['title' => "Conv {$i}"]));
                self::assertResponseStatusCodeSame(201);
                $body = json_decode($client->getResponse()->getContent(), true);
                if ($i === 0) {
                    $firstId = $body['id'];
                }
            }

            $client->request('GET', '/api/chat/conversations');
            $active = json_decode($client->getResponse()->getContent(), true)['conversations'];
            self::assertCount(10, $active, 'Toujours 10 conversations actives max.');

            $client->request('GET', '/api/chat/conversations?archived=1');
            $archived = json_decode($client->getResponse()->getContent(), true)['conversations'];
            self::assertCount(1, $archived);
            self::assertSame($firstId, $archived[0]['id'], 'La plus ancienne conversation a été archivée automatiquement.');
        } finally {
            $this->removeUser($user);
        }
    }

    public function testPostMessageAcceptsAndPersistsLevel(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-level-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user);
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();

            $bus = $this->createMock(MessageBusInterface::class);
            $bus->method('dispatch')->willReturn(new Envelope(new \stdClass()));
            static::getContainer()->set(MessageBusInterface::class, $bus);

            $client->loginUser($user);
            $server = ['CONTENT_TYPE' => 'application/json'];
            // Niveau invalide : 422.
            $client->request('POST', "/api/chat/conversations/{$id}/messages", server: $server, content: json_encode(['content' => 'ok', 'mode' => 'local', 'level' => 'turbo']));
            self::assertResponseStatusCodeSame(422);
            // Niveau valide : persisté sur les deux messages et exposé en lecture.
            $client->request('POST', "/api/chat/conversations/{$id}/messages", server: $server, content: json_encode(['content' => 'ok', 'mode' => 'local', 'level' => 'deep']));
            self::assertResponseStatusCodeSame(202);

            $em->clear();
            $messages = static::getContainer()->get(ChatMessageRepository::class)->findByConversationOrdered($conversation);
            self::assertSame('deep', $messages[0]->getLevel()->value);
            self::assertSame('deep', $messages[1]->getLevel()->value);

            $client->request('GET', "/api/chat/conversations/{$id}");
            self::assertResponseIsSuccessful();
            $body = json_decode($client->getResponse()->getContent(), true);
            self::assertSame('deep', $body['messages'][1]['level']);
            self::assertArrayHasKey('sources', $body['messages'][1]);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testPriorityEnginesGetAndPut(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-engines-');
        try {
            $client->loginUser($user);
            // Reset de la préférence (persistée en base entre les exécutions).
            static::getContainer()->get(KeyValueRepository::class)->removeByKey(KeyValueKey::ChatPriorityEngines);
            // Sans préférence enregistrée : défauts wikipedia.org/reddit.com (domaines).
            $client->request('GET', '/api/chat/priority-engines');
            self::assertResponseIsSuccessful();
            self::assertSame(['wikipedia.org', 'reddit.com'], json_decode($client->getResponse()->getContent(), true)['engines']);

            $server = ['CONTENT_TYPE' => 'application/json'];
            // Accepte noms de moteurs ET domaines (points autorisés).
            $client->request('PUT', '/api/chat/priority-engines', server: $server, content: json_encode(['engines' => ['Qwant', ' Reddit.com ', 'arxiv']]));
            self::assertResponseIsSuccessful();
            self::assertSame(['qwant', 'reddit.com', 'arxiv'], json_decode($client->getResponse()->getContent(), true)['engines']);

            $client->request('PUT', '/api/chat/priority-engines', server: $server, content: json_encode(['engines' => ['pas valide!']]));
            self::assertResponseStatusCodeSame(422);
        } finally {
            $this->removeUser($user);
        }
    }

    public function testDeleteConversationRemovesItAndItsMessages(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-del-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('À supprimer');
            $em->persist($conversation);
            $message = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Bonjour à supprimer')->setStatus(ChatMessageStatus::Done);
            $em->persist($message);
            $em->flush();
            $id = $conversation->getId();

            $client->loginUser($user);
            $client->request('DELETE', "/api/chat/conversations/{$id}");
            self::assertResponseStatusCodeSame(204);

            $em->clear();
            self::assertNull($em->find(ChatConversation::class, $id), 'Conversation supprimée.');
            self::assertNull($em->getRepository(ChatMessage::class)->findOneBy(['content' => 'Bonjour à supprimer']), 'Messages supprimés aussi.');
        } finally {
            $this->removeUser($user);
        }
    }

    public function testDeleteConversationOfOtherUserReturns404(): void
    {
        $client = static::createClient();
        $owner = $this->createUser('chat-del-owner-');
        $other = $this->createUser('chat-del-other-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($owner)->setTitle('Pas à toi');
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();

            $client->loginUser($other);
            $client->request('DELETE', "/api/chat/conversations/{$id}");
            self::assertResponseStatusCodeSame(404);

            $em->clear();
            self::assertNotNull($em->find(ChatConversation::class, $id), 'La conversation du propriétaire est intacte.');
        } finally {
            $this->removeUser($other);
            $this->removeUser($owner);
        }
    }

    public function testDeleteConversationWithPendingGenerationReturns409(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-del-busy-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user);
            $em->persist($conversation);
            $pending = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setStatus(ChatMessageStatus::Pending);
            $em->persist($pending);
            $em->flush();
            $id = $conversation->getId();

            $client->loginUser($user);
            $client->request('DELETE', "/api/chat/conversations/{$id}");
            self::assertResponseStatusCodeSame(409);

            $em->clear();
            self::assertNotNull($em->find(ChatConversation::class, $id), 'Génération en cours : la conversation est conservée.');
        } finally {
            $this->removeUser($user);
        }
    }

    public function testStreamEndpointValidatesInputConversationAndLock(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-stream-val-');
        $other = $this->createUser('chat-stream-other-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream val');
            $otherConversation = (new ChatConversation())->setUser($other)->setTitle('Autre');
            // Message assistant déjà en cours pour $user : verrou global.
            $running = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setStatus(ChatMessageStatus::Running);
            $em->persist($conversation);
            $em->persist($otherConversation);
            $em->persist($running);
            $em->flush();
            $id = $conversation->getId();
            $otherId = $otherConversation->getId();
            $server = ['CONTENT_TYPE' => 'application/json'];

            $client->loginUser($user);
            // JSON invalide.
            $client->request('POST', "/api/chat/conversations/{$id}/messages/stream", server: $server, content: '{');
            self::assertResponseStatusCodeSame(400);
            // Niveau invalide.
            $client->request('POST', "/api/chat/conversations/{$id}/messages/stream", server: $server, content: json_encode(['content' => 'ok', 'level' => 'turbo']));
            self::assertResponseStatusCodeSame(422);
            // Conversation d'un autre utilisateur.
            $client->request('POST', "/api/chat/conversations/{$otherId}/messages/stream", server: $server, content: json_encode(['content' => 'ok']));
            self::assertResponseStatusCodeSame(404);
            // Verrou : une génération est déjà en cours pour cet utilisateur.
            $client->request('POST', "/api/chat/conversations/{$id}/messages/stream", server: $server, content: json_encode(['content' => 'ok']));
            self::assertResponseStatusCodeSame(409);
            self::assertSame('Une réponse est déjà en cours de génération.', json_decode($client->getResponse()->getContent(), true)['error']);
        } finally {
            $this->removeUser($user);
            $this->removeUser($other);
        }
    }

    public function testStreamEndpointEmitsSseEventsAndPersistsDone(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-stream-ok-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream ok');
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();

            // Middleware LLM mocké : planification puis synthèse en SSE, /search renvoie une source.
            $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
                if (str_contains($url, '/search')) {
                    return new MockResponse(json_encode(['results' => [
                        ['title' => 'Doc A', 'url' => 'https://a.example', 'content' => 'extrait A'],
                    ]]));
                }
                if (str_contains($url, '/extract')) {
                    return new MockResponse(json_encode(['extracts' => []]));
                }
                self::assertStringContainsString('/v1/chat/completions', $url);
                $body = json_decode((string) $options['body'], true);
                if (!($body['stream'] ?? false)) {
                    // Appel de planification : requêtes de recherche en JSON.
                    return new MockResponse(json_encode(['choices' => [
                        ['message' => ['content' => '{"queries": ["requête test"]}']],
                    ]]));
                }
                self::assertTrue($body['stream'], 'Le flux SSE doit demander stream:true au middleware.');

                return new MockResponse([
                    "data: {\"choices\":[{\"delta\":{\"content\":\"Bonjour\"}}]}\n\n",
                    "data: {\"choices\":[{\"delta\":{\"content\":\" le monde\"}}]}\n\ndata: [DONE]\n\n",
                ], ['response_headers' => ['Content-Type' => 'text/event-stream']]);
            });
            static::getContainer()->set(HttpClientInterface::class, $http);

            $client->loginUser($user);
            $client->request(
                'POST',
                "/api/chat/conversations/{$id}/messages/stream",
                server: ['CONTENT_TYPE' => 'application/json'],
                content: json_encode(['content' => 'Salut', 'mode' => 'local', 'level' => 'standard']),
            );
            $response = $client->getResponse();
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('text/event-stream; charset=utf-8', $response->headers->get('Content-Type'));
            self::assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
            self::assertSame('no', $response->headers->get('X-Accel-Buffering'));
            // Le contenu SSE (events created/stage/token/done) est couvert par
            // ChatStreamServiceTest ; ici on vérifie la persistance en base.

            $em->clear();
            $stored = $em->find(ChatConversation::class, $id);
            $messages = static::getContainer()->get(ChatMessageRepository::class)->findByConversationOrdered($stored);
            self::assertCount(2, $messages);
            self::assertSame(ChatMessageRole::Assistant, $messages[1]->getRole());
            self::assertSame(ChatMessageStatus::Done, $messages[1]->getStatus());
            self::assertSame('Bonjour le monde', $messages[1]->getContent());
            self::assertEquals([['id' => 1, 'title' => 'Doc A', 'url' => 'https://a.example']], $messages[1]->getSources());
        } finally {
            $this->removeUser($user);
        }
    }

    public function testStreamEndpointEmitsErrorEventWhenMiddlewareIsDown(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-stream-err-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream err');
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();

            $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
                if (str_contains($url, '/search')) {
                    return new MockResponse(json_encode(['results' => []]));
                }

                return new MockResponse('{"detail":"indisponible"}', ['http_code' => 503]);
            });
            static::getContainer()->set(HttpClientInterface::class, $http);

            $client->loginUser($user);
            $client->request(
                'POST',
                "/api/chat/conversations/{$id}/messages/stream",
                server: ['CONTENT_TYPE' => 'application/json'],
                content: json_encode(['content' => 'Salut', 'mode' => 'local', 'level' => 'standard']),
            );
            $response = $client->getResponse();
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('text/event-stream; charset=utf-8', $response->headers->get('Content-Type'));

            $em->clear();
            $stored = $em->find(ChatConversation::class, $id);
            $messages = static::getContainer()->get(ChatMessageRepository::class)->findByConversationOrdered($stored);
            self::assertSame(ChatMessageStatus::Error, $messages[1]->getStatus());
            self::assertNotNull($messages[1]->getError());
        } finally {
            $this->removeUser($user);
        }
    }

    private function createUser(string $prefix): DashboardUser
    {
        $user = (new DashboardUser($prefix.bin2hex(random_bytes(6))))->setPassword('unused');
        $em = $this->manager();
        $em->persist($user);
        $em->flush();

        return $user;
    }

    public function testRetryMessageStreamResetsAndRegeneratesErroredLastMessage(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-retry-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Retry');
            $userMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::User)
                ->setContent('Bonjour ?')
                ->setMode('local')
                ->setLevel(\App\Enum\ChatMessageLevel::Standard)
                ->setStatus(ChatMessageStatus::Done);
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('réponse partielle')
                ->setMode('local')
                ->setLevel(\App\Enum\ChatMessageLevel::Standard)
                ->setStatus(ChatMessageStatus::Error)
                ->setError('Connexion interrompue : la génération a été arrêtée.')
                ->setStartedAt(new \DateTimeImmutable('-5 minutes'))
                ->setFinishedAt(new \DateTimeImmutable('-4 minutes'));
            $em->persist($conversation);
            $em->persist($userMessage);
            $em->persist($assistant);
            $em->flush();
            $conversationId = $conversation->getId();
            $messageId = $assistant->getId();

            $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
                if (str_contains($url, '/search')) {
                    return new MockResponse(json_encode(['results' => []]));
                }
                if (str_contains($url, '/extract')) {
                    return new MockResponse(json_encode(['extracts' => []]));
                }
                $body = json_decode((string) $options['body'], true);
                if (($body['stream'] ?? false) !== true) {
                    return new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"queries": []}']]]]));
                }

                return new MockResponse([
                    "data: {\"choices\":[{\"delta\":{\"content\":\"Régénéré.\"}}]}\n\n",
                    "data: [DONE]\n\n",
                ], ['response_headers' => ['Content-Type' => 'text/event-stream']]);
            });
            static::getContainer()->set(HttpClientInterface::class, $http);

            $client->loginUser($user);
            $client->request('POST', "/api/chat/conversations/{$conversationId}/messages/{$messageId}/retry");

            self::assertSame(200, $client->getResponse()->getStatusCode());
            self::assertSame('text/event-stream; charset=utf-8', $client->getResponse()->headers->get('Content-Type'));

            $em->clear();
            $reloaded = static::getContainer()->get(ChatMessageRepository::class)->find($messageId);
            self::assertSame(ChatMessageStatus::Done, $reloaded->getStatus(), 'Message en erreur réinitialisé puis régénéré.');
            self::assertSame('Régénéré.', $reloaded->getContent());
            self::assertNull($reloaded->getError());
            self::assertNotNull($reloaded->getStartedAt(), 'Dates de suivi remises puis renseignées par la régénération.');
        } finally {
            $this->removeUser($user);
        }
    }

    public function testRetryMessageStreamRejectsNonErrorOrNonLastMessages(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-retry-guard-');
        $other = $this->createUser('chat-retry-other-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Retry guards');
            $userMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Q')->setMode('local')->setLevel(\App\Enum\ChatMessageLevel::Standard)->setStatus(ChatMessageStatus::Done);
            $doneAssistant = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('Réponse OK')->setMode('local')->setLevel(\App\Enum\ChatMessageLevel::Standard)->setStatus(ChatMessageStatus::Done);
            $midError = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setMode('local')->setLevel(\App\Enum\ChatMessageLevel::Standard)->setStatus(ChatMessageStatus::Error)->setError('échec');
            $lastUserMessage = (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Q2')->setMode('local')->setLevel(\App\Enum\ChatMessageLevel::Standard)->setStatus(ChatMessageStatus::Done);
            $em->persist($conversation);
            $em->persist($userMessage);
            $em->persist($doneAssistant);
            $em->persist($midError);
            $em->persist($lastUserMessage);
            $em->flush();
            $conversationId = $conversation->getId();
            $doneId = $doneAssistant->getId();
            $midErrorId = $midError->getId();

            $client->loginUser($user);

            // Message done : pas une erreur → 409.
            $client->request('POST', "/api/chat/conversations/{$conversationId}/messages/{$doneId}/retry");
            self::assertResponseStatusCodeSame(409);

            // Message en erreur mais pas le dernier → 409.
            $client->request('POST', "/api/chat/conversations/{$conversationId}/messages/{$midErrorId}/retry");
            self::assertResponseStatusCodeSame(409);

            // Message inexistant → 404.
            $client->request('POST', "/api/chat/conversations/{$conversationId}/messages/999999/retry");
            self::assertResponseStatusCodeSame(404);

            // Conversation d'un autre utilisateur → 404.
            $client->request('POST', "/api/chat/conversations/999999/messages/{$doneId}/retry");
            self::assertResponseStatusCodeSame(404);

            $client->loginUser($other);
            $client->request('POST', "/api/chat/conversations/{$conversationId}/messages/{$doneId}/retry");
            self::assertResponseStatusCodeSame(404, 'Scoping user : la conversation d\'un autre utilisateur est introuvable.');
        } finally {
            $this->removeUser($user);
            $this->removeUser($other);
        }
    }

    private function removeUser(DashboardUser $user): void
    {
        $em = $this->manager();
        $em->clear();
        $stored = $em->getRepository(DashboardUser::class)->find($user->getId());
        if ($stored !== null) {
            $em->remove($stored);
            $em->flush();
        }
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
