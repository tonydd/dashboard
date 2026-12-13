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
use App\Service\Chat\ChatDefaultModeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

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
        $client->request('GET', '/api/chat/preferences');
        self::assertResponseStatusCodeSame(401);
        $client->request('PATCH', '/api/chat/conversations/1/archive', server: ['CONTENT_TYPE' => 'application/json'], content: '{"archived":true}');
        self::assertResponseStatusCodeSame(401);
        $client->request('POST', '/api/chat/conversations/1/messages/stream', server: ['CONTENT_TYPE' => 'application/json'], content: '{"content":"Salut"}');
        self::assertResponseStatusCodeSame(401);
        $client->request('POST', '/api/chat/conversations/1/messages/2/retry');
        $client->request('POST', '/api/chat/conversations/1/messages/2/stop');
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

    public function testPreferencesReturnsConfiguredDefault(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-pref-');
        $keyValues = static::getContainer()->get(KeyValueRepository::class);
        try {
            $keyValues->setValue(KeyValueKey::ChatDefaultModes, [$user->getId() => 'local:deep']);
            // Alias historique : exposé comme le niveau fusionné « local ».

            $client->loginUser($user);
            $client->request('GET', '/api/chat/preferences');
            self::assertResponseIsSuccessful();
            $body = json_decode($client->getResponse()->getContent(), true);
            self::assertSame('local', $body['defaultMode']);
            self::assertTrue($body['configured']);
            self::assertSame(ChatDefaultModeService::SELECTIONS, $body['modes']);
            self::assertSame(ChatDefaultModeService::LABELS, $body['labels']);
        } finally {
            $keyValues->removeByKey(KeyValueKey::ChatDefaultModes);
            $this->removeUser($user);
        }
    }

    public function testPreferencesFallsBackToCodeDefault(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-pref-fallback-');
        try {
            $client->loginUser($user);
            $client->request('GET', '/api/chat/preferences');
            self::assertResponseIsSuccessful();
            $body = json_decode($client->getResponse()->getContent(), true);
            self::assertSame('local', $body['defaultMode']);
            self::assertFalse($body['configured']);
            self::assertSame(ChatDefaultModeService::SELECTIONS, $body['modes']);
            self::assertSame(ChatDefaultModeService::LABELS, $body['labels']);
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
            self::assertSame('local', $messages[0]->getLevel()->value, 'Alias historique normalisé en local.');
            self::assertSame('local', $messages[1]->getLevel()->value);

            $client->request('GET', "/api/chat/conversations/{$id}");
            self::assertResponseIsSuccessful();
            $body = json_decode($client->getResponse()->getContent(), true);
            self::assertSame('local', $body['messages'][1]['level']);
            self::assertArrayHasKey('sources', $body['messages'][1]);
        } finally {
            $this->removeUser($user);
        }
    }

    /**
     * Niveau Investigation (recherche multi-tours) : accepté, persisté sur les
     * deux messages et exposé en lecture — dans un test séparé car le bus
     * mocké laisse la réponse assistant Pending, ce qui bloque l'envoi suivant
     * du même utilisateur (409 « génération en cours »).
     */
    public function testPostMessageAcceptsInvestigationLevel(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-invest-');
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
            $client->request('POST', "/api/chat/conversations/{$id}/messages", server: $server, content: json_encode(['content' => 'ok', 'mode' => 'local', 'level' => 'research']));
            self::assertResponseStatusCodeSame(202);

            $em->clear();
            $messages = static::getContainer()->get(ChatMessageRepository::class)->findByConversationOrdered($conversation);
            self::assertSame('local', $messages[0]->getLevel()->value, 'Alias historique normalisé en local.');
            self::assertSame('local', $messages[1]->getLevel()->value);

            $client->request('GET', "/api/chat/conversations/{$id}");
            self::assertResponseIsSuccessful();
            $body = json_decode($client->getResponse()->getContent(), true);
            self::assertSame('local', $body['messages'][1]['level']);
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

    public function testStreamEndpointDispatchesAsyncAndRelaysEvents(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-stream-ok-');
        // Installation unique par exécution : la clé push_device est unique et
        // un run interrompu ne doit pas faire échouer le suivant.
        $installation = bin2hex(random_bytes(32));
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream ok');
            // Appareil push actif : identifié par le header X-Push-Installation.
            $device = (new \App\Entity\PushDevice())
                ->setInstallationId($installation)
                ->setCredentialHash(hash('sha256', 'credential'))
                ->setName('Test')
                ->setEndpoint('https://push.example/'.$installation)
                ->setPublicKey('key')
                ->setAuthToken('auth')
                ->setActive(true)
                ->setCreatedAt(new \DateTimeImmutable())
                ->setUpdatedAt(new \DateTimeImmutable());
            $em->persist($conversation);
            $em->persist($device);
            $em->flush();
            $id = $conversation->getId();

            $dispatched = [];
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
                $dispatched[] = $message;

                return new Envelope($message);
            });
            static::getContainer()->set(MessageBusInterface::class, $bus);

            // Bus d'événements scripté : simule le worker (events created+done).
            $eventBus = new class implements \App\Service\Chat\ChatEventBus {
                public function publish(int $messageId, string $event, array $payload): void
                {
                }

                public function fetch(int $messageId, int $cursor): array
                {
                    return $cursor === 0 ? [
                        ['event' => 'created', 'payload' => ['messageId' => $messageId]],
                        ['event' => 'done', 'payload' => ['messageId' => $messageId, 'status' => 'done', 'content' => 'Réponse du worker.', 'sources' => []]],
                    ] : [];
                }
            };
            static::getContainer()->set(\App\Service\Chat\ChatEventBus::class, $eventBus);

            $client->loginUser($user);
            $client->request(
                'POST',
                "/api/chat/conversations/{$id}/messages/stream",
                server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PUSH_INSTALLATION' => $installation],
                content: json_encode(['content' => 'Salut', 'mode' => 'local', 'level' => 'standard']),
            );
            $response = $client->getResponse();
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('text/event-stream; charset=utf-8', $response->headers->get('Content-Type'));
            // BrowserKit ne capture pas la sortie du StreamedResponse : le
            // contenu du relais est couvert par ChatStreamRelayTest.

            // La génération part au worker : le message reste pending ici, et
            // l'appareil push à l'origine est passé dans le message.
            self::assertCount(1, $dispatched);
            self::assertInstanceOf(GenerateChatReply::class, $dispatched[0]);
            self::assertSame($device->getId(), $dispatched[0]->pushDeviceId);

            $em->clear();
            $stored = $em->find(ChatConversation::class, $id);
            $messages = static::getContainer()->get(ChatMessageRepository::class)->findByConversationOrdered($stored);
            self::assertCount(2, $messages);
            self::assertSame(ChatMessageRole::Assistant, $messages[1]->getRole());
            self::assertSame(ChatMessageStatus::Pending, $messages[1]->getStatus(), 'La génération est asynchrone : elle vit dans le worker.');
        } finally {
            $this->removeDevice($installation);
            $this->removeUser($user);
        }
    }

    public function testRelayEndpointReattachesRunningMessageWithoutDispatch(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-relay-ok-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Relay');
            $assistant = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setMode('local')
                ->setLevel(\App\Enum\ChatMessageLevel::Standard)
                ->setStatus(ChatMessageStatus::Running);
            $em->persist($conversation);
            $em->persist($assistant);
            $em->flush();
            $id = $conversation->getId();
            $messageId = $assistant->getId();

            // Aucune génération ne doit être déclenchée : le ré-attachement
            // ne fait que relire le bus.
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->expects(self::never())->method('dispatch');
            static::getContainer()->set(MessageBusInterface::class, $bus);

            $eventBus = new class implements \App\Service\Chat\ChatEventBus {
                public function publish(int $messageId, string $event, array $payload): void
                {
                }

                public function fetch(int $messageId, int $cursor): array
                {
                    return $cursor === 0 ? [
                        ['event' => 'created', 'payload' => ['messageId' => $messageId]],
                        ['event' => 'done', 'payload' => ['messageId' => $messageId, 'status' => 'done', 'content' => 'Rejoué.', 'sources' => []]],
                    ] : [];
                }
            };
            static::getContainer()->set(\App\Service\Chat\ChatEventBus::class, $eventBus);

            $client->loginUser($user);
            $client->request('GET', "/api/chat/conversations/{$id}/messages/{$messageId}/stream");
            $response = $client->getResponse();
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('text/event-stream; charset=utf-8', $response->headers->get('Content-Type'));
        } finally {
            $this->removeUser($user);
        }
    }

    public function testRelayEndpointRejectsTerminalAndForeignMessages(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-relay-ko-');
        $other = $this->createUser('chat-relay-other-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Relay ko');
            $foreign = (new ChatConversation())->setUser($other)->setTitle('Étrangère');
            $running = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setMode('local')
                ->setLevel(\App\Enum\ChatMessageLevel::Standard)
                ->setStatus(ChatMessageStatus::Running);
            $done = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('Fini')
                ->setMode('local')
                ->setLevel(\App\Enum\ChatMessageLevel::Standard)
                ->setStatus(ChatMessageStatus::Done);
            $userMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::User)
                ->setContent('q')
                ->setStatus(ChatMessageStatus::Done);
            $em->persist($conversation);
            $em->persist($foreign);
            $em->persist($running);
            $em->persist($done);
            $em->persist($userMessage);
            $em->flush();

            $client->loginUser($user);
            // Message terminé : rien à relayer.
            $client->request('GET', "/api/chat/conversations/{$conversation->getId()}/messages/{$done->getId()}/stream");
            self::assertResponseStatusCodeSame(409);
            // Message d'une autre conversation ou utilisateur : invisible.
            $client->request('GET', "/api/chat/conversations/{$conversation->getId()}/messages/99999999/stream");
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', "/api/chat/conversations/{$foreign->getId()}/messages/{$running->getId()}/stream");
            self::assertResponseStatusCodeSame(404);
            // Message utilisateur : pas relayable.
            $client->request('GET', "/api/chat/conversations/{$conversation->getId()}/messages/{$userMessage->getId()}/stream");
            self::assertResponseStatusCodeSame(404);
        } finally {
            $this->removeUser($user);
            $this->removeUser($other);
        }
    }

    public function testStreamEndpointWithoutPushIdentityDispatchesWithoutDevice(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-stream-nodev-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream nodev');
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();

            $dispatched = [];
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
                $dispatched[] = $message;

                return new Envelope($message);
            });
            static::getContainer()->set(MessageBusInterface::class, $bus);

            $eventBus = new class implements \App\Service\Chat\ChatEventBus {
                public function publish(int $messageId, string $event, array $payload): void
                {
                }

                public function fetch(int $messageId, int $cursor): array
                {
                    return $cursor === 0 ? [
                        ['event' => 'created', 'payload' => ['messageId' => $messageId]],
                        ['event' => 'done', 'payload' => ['messageId' => $messageId, 'status' => 'done', 'content' => 'Ok.', 'sources' => []]],
                    ] : [];
                }
            };
            static::getContainer()->set(\App\Service\Chat\ChatEventBus::class, $eventBus);

            $client->loginUser($user);
            $client->request(
                'POST',
                "/api/chat/conversations/{$id}/messages/stream",
                server: ['CONTENT_TYPE' => 'application/json'],
                content: json_encode(['content' => 'Salut']),
            );
            self::assertSame(200, $client->getResponse()->getStatusCode());

            self::assertCount(1, $dispatched);
            self::assertInstanceOf(GenerateChatReply::class, $dispatched[0]);
            self::assertNull($dispatched[0]->pushDeviceId, 'Sans identité push (ou appareil inconnu), aucune notification ne sera envoyée.');
        } finally {
            $this->removeUser($user);
        }
    }

    public function testStreamEndpointRelaysErrorEventFromWorker(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-stream-err-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user)->setTitle('Stream err');
            $em->persist($conversation);
            $em->flush();
            $id = $conversation->getId();

            $bus = $this->createMock(MessageBusInterface::class);
            $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
            static::getContainer()->set(MessageBusInterface::class, $bus);

            $eventBus = new class implements \App\Service\Chat\ChatEventBus {
                public function publish(int $messageId, string $event, array $payload): void
                {
                }

                public function fetch(int $messageId, int $cursor): array
                {
                    return $cursor === 0 ? [
                        ['event' => 'created', 'payload' => ['messageId' => $messageId]],
                        ['event' => 'error', 'payload' => ['messageId' => $messageId, 'message' => 'Le backend LLM local est indisponible.']],
                    ] : [];
                }
            };
            static::getContainer()->set(\App\Service\Chat\ChatEventBus::class, $eventBus);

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
            // BrowserKit ne capture pas la sortie du StreamedResponse : le
            // contenu du relais est couvert par ChatStreamRelayTest.
        } finally {
            $this->removeUser($user);
        }
    }

    private function removeDevice(string $installation): void
    {
        $em = $this->manager();
        $device = $em->getRepository(\App\Entity\PushDevice::class)->findOneBy(['installationId' => $installation]);
        if ($device !== null) {
            $em->remove($device);
            $em->flush();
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

    public function testRetryMessageStreamResetsAndDispatchesGeneration(): void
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
                ->setError('Le backend LLM local est indisponible.')
                ->setStartedAt(new \DateTimeImmutable('-5 minutes'))
                ->setFinishedAt(new \DateTimeImmutable('-4 minutes'));
            $em->persist($conversation);
            $em->persist($userMessage);
            $em->persist($assistant);
            $em->flush();
            $conversationId = $conversation->getId();
            $messageId = $assistant->getId();

            $dispatched = [];
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
                $dispatched[] = $message;

                return new Envelope($message);
            });
            static::getContainer()->set(MessageBusInterface::class, $bus);

            $eventBus = new class implements \App\Service\Chat\ChatEventBus {
                public function publish(int $messageId, string $event, array $payload): void
                {
                }

                public function fetch(int $messageId, int $cursor): array
                {
                    return $cursor === 0 ? [
                        ['event' => 'created', 'payload' => ['messageId' => $messageId]],
                        ['event' => 'done', 'payload' => ['messageId' => $messageId, 'status' => 'done', 'content' => 'Régénéré.', 'sources' => []]],
                    ] : [];
                }
            };
            static::getContainer()->set(\App\Service\Chat\ChatEventBus::class, $eventBus);

            $client->loginUser($user);
            $client->request('POST', "/api/chat/conversations/{$conversationId}/messages/{$messageId}/retry");

            self::assertSame(200, $client->getResponse()->getStatusCode());
            self::assertSame('text/event-stream; charset=utf-8', $client->getResponse()->headers->get('Content-Type'));
            // BrowserKit ne capture pas la sortie du StreamedResponse : le
            // contenu du relais est couvert par ChatStreamRelayTest.

            self::assertCount(1, $dispatched);
            self::assertInstanceOf(GenerateChatReply::class, $dispatched[0]);
            self::assertSame($messageId, $dispatched[0]->chatMessageId);

            $em->clear();
            $reloaded = static::getContainer()->get(ChatMessageRepository::class)->find($messageId);
            self::assertSame(ChatMessageStatus::Pending, $reloaded->getStatus(), 'Message en erreur réinitialisé et redispatché (génération async).');
            self::assertNull($reloaded->getError());
            self::assertNull($reloaded->getFinishedAt(), 'Dates de suivi remises à zéro pour la relance.');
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

    public function testStopMessageCancelsRunningGenerationAndRejectsTerminal(): void
    {
        $client = static::createClient();
        $user = $this->createUser('chat-stop-');
        try {
            $em = $this->manager();
            $conversation = (new ChatConversation())->setUser($user);
            $running = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('Texte partiel')
                ->setStatus(ChatMessageStatus::Running);
            $done = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('Réponse complète')
                ->setStatus(ChatMessageStatus::Done);
            $em->persist($conversation);
            $em->persist($running);
            $em->persist($done);
            $em->flush();
            $conversationId = $conversation->getId();
            $runningId = $running->getId();
            $doneId = $done->getId();

            $client->loginUser($user);

            // Message en cours : annulable, statut stopped posé immédiatement.
            $client->request('POST', "/api/chat/conversations/{$conversationId}/messages/{$runningId}/stop");
            self::assertResponseStatusCodeSame(200);
            self::assertSame('stopped', json_decode($client->getResponse()->getContent(), true)['status']);

            // Message déjà terminé : refus 409, contenu inchangé.
            $client->request('POST', "/api/chat/conversations/{$conversationId}/messages/{$doneId}/stop");
            self::assertResponseStatusCodeSame(409);

            // Message d'une autre conversation : introuvable.
            $client->request('POST', "/api/chat/conversations/999999/messages/{$runningId}/stop");
            self::assertResponseStatusCodeSame(404);

            $em->clear();
            $stored = $em->find(ChatMessage::class, $runningId);
            self::assertSame(ChatMessageStatus::Stopped, $stored->getStatus());
            self::assertSame('Texte partiel', $stored->getContent());
            $storedDone = $em->find(ChatMessage::class, $doneId);
            self::assertSame(ChatMessageStatus::Done, $storedDone->getStatus());
        } finally {
            $this->removeUser($user);
        }
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
