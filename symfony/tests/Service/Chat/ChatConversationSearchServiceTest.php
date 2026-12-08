<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageLevel;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Repository\ChatConversationRepository;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use App\Service\Chat\ChatConversationSearchService;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatConversationSearchServiceTest extends TestCase
{
    /** Date de référence des échanges passés : toujours ancienne (aucun bonus de récence). */
    private const PAST = '2024-05-01 10:00:00';

    private function memoryService(): ChatMemoryService
    {
        return new ChatMemoryService(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(ChatMessageRepository::class),
            $this->createMock(ChatUserProfileRepository::class),
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            new NullLogger(),
        );
    }

    /** Conversation pourvue d'un identifiant (clé du dédoublonnage et de l'exclusion). */
    private function conversation(DashboardUser $user, int $id, string $title): ChatConversation
    {
        $conversation = (new ChatConversation())->setUser($user)->setTitle($title)->setUpdatedAt(new \DateTimeImmutable(self::PAST));
        $property = new \ReflectionProperty(ChatConversation::class, 'id');
        $property->setAccessible(true);
        $property->setValue($conversation, $id);

        return $conversation;
    }

    private function message(ChatConversation $conversation, string $content, string $summary = ''): ChatMessage
    {
        $message = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent($content)
            ->setFinishedAt(new \DateTimeImmutable(self::PAST));
        if ($summary !== '') {
            $message->setSummary($summary);
        }

        return $message;
    }

    /** Réponse chat non streamée (JSON OpenAI). */
    private function chatResponse(string $content): MockResponse
    {
        return new MockResponse(json_encode(['choices' => [['message' => ['content' => $content]]]]));
    }

    public function testSearchScoresDedupesPerConversationAndQueriesWithoutCurrentConversation(): void
    {
        $user = new DashboardUser('searcher');
        $chaudiere = $this->conversation($user, 11, 'Chaudière');
        $vmc = $this->conversation($user, 22, 'VMC');
        $candidates = [
            $this->message($chaudiere, "L'entretien de la chaudière coûte 150 € par an."),
            $this->message($chaudiere, "Quand faire l'entretien de la chaudière ?"),
            $this->message($chaudiere, "Troisième extrait sur la chaudière et son entretien."),
            $this->message($vmc, "Quel entretien pour la VMC ?"),
        ];

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->expects(self::once())
            ->method('searchUserHistory')
            ->with($user, ['entretien', 'chaudière'], 99, 60)
            ->willReturn($candidates);

        $service = new ChatConversationSearchService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            $messages,
            $this->createMock(ChatConversationRepository::class),
            $this->memoryService(),
        );

        $hits = $service->search($user, 'entretien chaudière', 99);

        // Deux extraits au plus par conversation, le reste venant des autres.
        self::assertCount(3, $hits);
        self::assertSame(['Chaudière', 'Chaudière', 'VMC'], array_column($hits, 'title'));
        self::assertSame('01/05/2024', $hits[0]['date']);
        self::assertStringContainsString('entretien', $hits[0]['excerpt']);
        self::assertStringContainsString('VMC', $hits[2]['excerpt']);
    }

    public function testSearchIgnoresCandidatesWithoutMatchingWord(): void
    {
        $user = new DashboardUser('searcher');
        $conversation = $this->conversation($user, 11, 'Poubelles');
        $messages = $this->createMock(ChatMessageRepository::class);
        // Mot-clé indexé uniquement (colonne keywords) : aucun mot dans le texte.
        $messages->method('searchUserHistory')->willReturn([
            $this->message($conversation, 'Rien à voir ici.', 'Aucun rapport avec la question.'),
        ]);

        $service = new ChatConversationSearchService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            $messages,
            $this->createMock(ChatConversationRepository::class),
            $this->memoryService(),
        );

        self::assertSame([], $service->search($user, 'entretien chaudière', 99));
    }

    public function testRecallReturnsSectionWhenTheModelAsksForPastConversations(): void
    {
        $user = new DashboardUser('searcher');
        $conversation = $this->conversation($user, 99, 'Entretien chaudière');
        $previous = $this->conversation($user, 11, 'Chaudière');
        $prompts = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$prompts): MockResponse {
            $messages = json_decode((string) ($options['body'] ?? '{}'), true)['messages'] ?? [];
            $prompts[] = (string) ($messages[1]['content'] ?? '');

            return new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"query": "entretien chaudière"}']]]]));
        });

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('searchUserHistory')->willReturn([
            $this->message($previous, "L'entretien de la chaudière coûte 150 € par an."),
        ]);
        $conversations = $this->createMock(ChatConversationRepository::class);
        $conversations->method('findActiveByUser')->willReturn([$conversation, $previous]);

        $service = new ChatConversationSearchService(
            new ChatMiddlewareClient($http, 'http://127.0.0.1:8090', 'token'),
            $messages,
            $conversations,
            $this->memoryService(),
        );

        $section = $service->recall($conversation, 'Et pour l\'entretien de la chaudière ?', ChatMessageLevel::Deep);

        self::assertStringStartsWith('CONVERSATIONS PASSÉES DE L\'UTILISATEUR', $section);
        self::assertStringContainsString('« Chaudière »', $section);
        self::assertStringContainsString('150 € par an', $section);
        // La décision reçoit les titres des autres conversations, jamais la courante.
        self::assertStringContainsString('Chaudière (01/05/2024)', $prompts[0]);
        self::assertStringNotContainsString('Entretien chaudière (01/05/2024)', $prompts[0]);
    }

    public function testRecallIsSkippedWhenTheModelAnswersWithoutHistory(): void
    {
        $user = new DashboardUser('searcher');
        $conversation = $this->conversation($user, 99, 'Météo');
        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->expects(self::never())->method('searchUserHistory');

        $service = new ChatConversationSearchService(
            new ChatMiddlewareClient(new MockHttpClient([$this->chatResponse('{"answer": true}')]), 'http://127.0.0.1:8090', 'token'),
            $messages,
            $this->createMock(ChatConversationRepository::class),
            $this->memoryService(),
        );

        self::assertSame('', $service->recall($conversation, 'Quel temps fera-t-il demain ?', ChatMessageLevel::Investigation));
    }

    public function testRecallIsSkippedWhenTheMiddlewareIsUnavailable(): void
    {
        $user = new DashboardUser('searcher');
        $conversation = $this->conversation($user, 99, 'Météo');

        $service = new ChatConversationSearchService(
            new ChatMiddlewareClient(new MockHttpClient(static fn (): never => throw new TransportException('injoignable')), 'http://127.0.0.1:8090', 'token'),
            $this->createMock(ChatMessageRepository::class),
            $this->createMock(ChatConversationRepository::class),
            $this->memoryService(),
        );

        self::assertSame('', $service->recall($conversation, 'Comme la dernière fois ?', ChatMessageLevel::Deep));
    }

    public function testExecuteRequiresAQuery(): void
    {
        $user = new DashboardUser('searcher');

        $service = new ChatConversationSearchService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            $this->createMock(ChatMessageRepository::class),
            $this->createMock(ChatConversationRepository::class),
            $this->memoryService(),
        );

        $outcome = $service->execute([], $this->conversation($user, 99, 'Courante'));

        self::assertFalse($outcome['ok']);
        self::assertStringContainsString('query', (string) $outcome['error']);
    }

    public function testExecuteReturnsHitsOfTheCurrentUser(): void
    {
        $user = new DashboardUser('searcher');
        $conversation = $this->conversation($user, 99, 'Entretien chaudière');
        $previous = $this->conversation($user, 11, 'Chaudière');
        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->expects(self::once())
            ->method('searchUserHistory')
            ->with($user, ['entretien', 'chaudière'], 99, 60)
            ->willReturn([$this->message($previous, "L'entretien de la chaudière coûte 150 € par an.")]);

        $service = new ChatConversationSearchService(
            new ChatMiddlewareClient(new MockHttpClient([]), 'http://127.0.0.1:8090', 'token'),
            $messages,
            $this->createMock(ChatConversationRepository::class),
            $this->memoryService(),
        );

        $outcome = $service->execute(['query' => 'entretien chaudière'], $conversation);

        self::assertTrue($outcome['ok']);
        self::assertSame(1, $outcome['data']['count']);
        self::assertSame('Chaudière', $outcome['data']['hits'][0]['conversation']);
        self::assertSame('01/05/2024', $outcome['data']['hits'][0]['date']);
    }
}
