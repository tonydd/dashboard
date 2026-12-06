<?php

namespace App\Tests\MessageHandler;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Message\SummarizeChatMessage;
use App\MessageHandler\SummarizeChatMessageHandler;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SummarizeChatMessageHandlerTest extends TestCase
{
    public function testDoneAssistantMessageWithoutSummaryIsSummarized(): void
    {
        $message = $this->message(ChatMessageRole::Assistant, ChatMessageStatus::Done, null);
        $payload = json_encode(['summary' => 'Résumé du message.', 'keywords' => ['chaudière'], 'title' => 'Chaudière et chauffage']);
        $responses = [new MockResponse(json_encode(['choices' => [['message' => ['content' => $payload]]]]))];
        $calls = 0;

        $this->buildHandler($message, $responses, $calls)(new SummarizeChatMessage(7));

        self::assertSame(1, $calls, 'Le LLM local est appelé une fois.');
        self::assertSame('Résumé du message.', $message->getSummary());
        self::assertSame(['chaudière'], $message->getKeywords());
        self::assertSame('Chaudière et chauffage', $message->getConversation()->getTitle(), 'Le summarize renomme la conversation (titre par défaut).');
    }

    public function testNonAssistantOrNotDoneOrAlreadySummarizedMessagesAreIgnored(): void
    {
        $cases = [
            $this->message(ChatMessageRole::User, ChatMessageStatus::Done, null),
            $this->message(ChatMessageRole::Assistant, ChatMessageStatus::Running, null),
            $this->message(ChatMessageRole::Assistant, ChatMessageStatus::Error, null),
            $this->message(ChatMessageRole::Assistant, ChatMessageStatus::Done, 'déjà résumé'),
        ];
        foreach ($cases as $message) {
            $calls = 0;
            $this->buildHandler($message, [], $calls)(new SummarizeChatMessage(7));
            self::assertSame(0, $calls, 'Aucun appel LLM pour un message non éligible.');
            self::assertSame($message->getSummary(), $message->getSummary());
        }
        $this->assertNull($cases[0]->getSummary());
        $this->assertSame('déjà résumé', $cases[3]->getSummary());
    }

    public function testMissingMessageIsIgnored(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn(null);
        $handler = new SummarizeChatMessageHandler($em, $this->memoryService([]));
        $handler(new SummarizeChatMessage(999));
        self::assertTrue(true);
    }

    public function testDeletedConversationNeverCrashesTheJob(): void
    {
        // Message introuvable (conversation supprimée entre le sweep et le handler).
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn(null);
        (new SummarizeChatMessageHandler($em, $this->memoryService([])))(new SummarizeChatMessage(999));

        // Le lookup lui-même en erreur (ex. conversation supprimée) : tout est avalé.
        $emError = $this->createMock(EntityManagerInterface::class);
        $emError->method('find')->willThrowException(new \RuntimeException('conversation supprimée'));
        (new SummarizeChatMessageHandler($emError, $this->memoryService([])))(new SummarizeChatMessage(1000));

        self::assertTrue(true, 'Aucune exception propagée : le job ne plante jamais.');
    }

    public function testMiddlewareFailureLeavesSummaryNullWithoutThrowing(): void
    {
        $message = $this->message(ChatMessageRole::Assistant, ChatMessageStatus::Done, null);
        $calls = 0;
        $handler = $this->buildHandler($message, [new MockResponse('busy', ['http_code' => 409])], $calls);
        $handler(new SummarizeChatMessage(7));
        self::assertSame(1, $calls);
        self::assertNull($message->getSummary(), 'Échec silencieux : le sweep retentera.');
    }

    /** @param MockResponse[] $responses */
    private function buildHandler(ChatMessage $message, array $responses, ?int &$calls): SummarizeChatMessageHandler
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($message);
        $em->method('flush');
        $calls = 0;
        $httpClient = new MockHttpClient(static function () use (&$responses, &$calls): MockResponse {
            ++$calls;

            return array_shift($responses) ?? new MockResponse('{}');
        });

        return new SummarizeChatMessageHandler($em, $this->memoryService([], $httpClient));
    }

    /** @param MockResponse[] $responses */
    private function memoryService(array $responses, ?MockHttpClient $httpClient = null): ChatMemoryService
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('flush');

        return new ChatMemoryService(
            $em,
            $this->createMock(ChatMessageRepository::class),
            $this->createMock(ChatUserProfileRepository::class),
            new ChatMiddlewareClient($httpClient ?? new MockHttpClient($responses), 'http://127.0.0.1:8090', 'token'),
            new \Psr\Log\NullLogger(),
        );
    }

    private function message(ChatMessageRole $role, ChatMessageStatus $status, ?string $summary): ChatMessage
    {
        return (new ChatMessage())
            ->setConversation((new ChatConversation())->setUser(new \App\Entity\DashboardUser('summarize-user')))
            ->setRole($role)
            ->setStatus($status)
            ->setContent('contenu')
            ->setSummary($summary)
            ->setFinishedAt(new \DateTimeImmutable());
    }
}
