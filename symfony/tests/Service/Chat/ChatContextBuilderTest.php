<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Repository\ChatMessageRepository;
use App\Entity\DashboardUser;
use App\Service\Chat\ChatContextBuilder;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use PHPUnit\Framework\TestCase;

final class ChatContextBuilderTest extends TestCase
{
    public function testBuildReturnsStableSystemPromptAndSlidingWindow(): void
    {
        $conversation = new ChatConversation();
        $messages = [];
        for ($i = 1; $i <= 25; ++$i) {
            $role = $i % 2 === 1 ? ChatMessageRole::User : ChatMessageRole::Assistant;
            $messages[] = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole($role)
                ->setContent("Message {$i}")
                ->setStatus(ChatMessageStatus::Done);
        }
        // Le message assistant pending courant (contenu vide) doit être ignoré.
        $messages[] = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setContent('')
            ->setStatus(ChatMessageStatus::Pending);

        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);
        $builder = new ChatContextBuilder($repository, $this->memoryService());

        $prompt = $builder->build($conversation);
        // 1 system + 20 derniers messages non vides (25 messages pleins, le pending exclu)
        self::assertCount(21, $prompt);
        self::assertSame('system', $prompt[0]['role']);
        self::assertSame($prompt[0]['content'], $builder->build($conversation)[0]['content'], 'Le system prompt doit être stable.');
        // Fenêtre glissante : le premier message retenu est le n°6, le dernier le n°25.
        self::assertSame('Message 6', $prompt[1]['content']);
        self::assertSame('Message 25', $prompt[20]['content']);
        self::assertSame('user', $prompt[20]['role']);
        self::assertSame('assistant', $prompt[19]['role']);
    }

    public function testBuildWithShortHistoryKeepsAllMessages(): void
    {
        $conversation = new ChatConversation();
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Bonjour'),
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('Salut !'),
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Ça va ?'),
        ];
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);

        $prompt = (new ChatContextBuilder($repository, $this->memoryService()))->build($conversation, null, 20);
        self::assertCount(4, $prompt);
        self::assertSame('Ça va ?', $prompt[3]['content']);
    }

    public function testBuildInjectsMemorySectionIntoSystemPromptWhenUserProvided(): void
    {
        $user = new DashboardUser('ctx-user');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Bonjour'),
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('Salut !'),
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Et pour la chaudière ?'),
        ];
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);

        $memoryRepository = $this->createMock(ChatMessageRepository::class);
        $memoryRepository->method('searchKeywords')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)
                ->setStatus(ChatMessageStatus::Done)->setContent('x')
                ->setSummary('La chaudière chauffe bien.')->setKeywords(['chaudière']),
        ]);

        $prompt = (new ChatContextBuilder($repository, $this->memoryService($memoryRepository)))->build($conversation, $user);

        self::assertSame('system', $prompt[0]['role']);
        self::assertStringContainsString('Tu es l\'assistant', $prompt[0]['content']);
        self::assertStringContainsString('Mémoire (déjà connu) :', $prompt[0]['content'], 'Section mémoire injectée après le system prompt.');
        self::assertStringContainsString('La chaudière chauffe bien.', $prompt[0]['content']);
        self::assertCount(4, $prompt);
    }

    public function testBuildWithoutUserSkipsMemory(): void
    {
        $conversation = new ChatConversation();
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Bonjour'),
        ]);
        $prompt = (new ChatContextBuilder($repository, $this->memoryService()))->build($conversation);
        self::assertCount(2, $prompt);
        self::assertStringNotContainsString('Mémoire', $prompt[0]['content'], 'Pas de mémoire sans utilisateur.');
    }

    public function testSystemPromptForcesLanguageOfLastUserMessage(): void
    {
        $conversation = new ChatConversation();
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Bonjour, comment ça va ?'),
        ]);
        $builder = new ChatContextBuilder($repository, $this->memoryService());
        self::assertStringContainsString('Réponds impérativement en français.', $builder->build($conversation)[0]['content']);

        $conversationEn = new ChatConversation();
        $repositoryEn = $this->createMock(ChatMessageRepository::class);
        $repositoryEn->method('findByConversationOrdered')->willReturn([
            (new ChatMessage())->setConversation($conversationEn)->setRole(ChatMessageRole::User)->setContent('What is the weather like today?'),
        ]);
        $builderEn = new ChatContextBuilder($repositoryEn, $this->memoryService());
        self::assertStringContainsString('Réponds impérativement en anglais.', $builderEn->build($conversationEn)[0]['content']);
    }

    public function testBuildProUsesExpertSystemPromptAndKeepsHistoryAndMemory(): void
    {
        $conversation = new ChatConversation();
        $user = new DashboardUser('pro-user');
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Question pointue'),
        ]);
        $builder = new ChatContextBuilder($repository, $this->memoryService());

        $prompt = $builder->buildPro($conversation, $user);
        self::assertSame('system', $prompt[0]['role']);
        self::assertStringContainsString('expert', $prompt[0]['content']);
        self::assertStringContainsString('je ne sais pas', $prompt[0]['content']);
        self::assertStringContainsString('fact-check', $prompt[0]['content']);
        self::assertSame('user', $prompt[1]['role']);
        self::assertSame('Question pointue', $prompt[1]['content']);
        // Le prompt pro doit rester stable d'un appel à l'autre.
        self::assertSame($prompt[0]['content'], $builder->buildPro($conversation, $user)[0]['content']);
        // Et distinct du prompt local.
        self::assertNotSame($builder->build($conversation)[0]['content'], $prompt[0]['content']);
    }

    private function memoryService(?ChatMessageRepository $repository = null, array $httpResponses = []): ChatMemoryService
    {
        $em = $this->createMock(EntityManagerInterface::class);

        return new ChatMemoryService(
            $em,
            $repository ?? $this->createMock(ChatMessageRepository::class),
            new ChatMiddlewareClient(new MockHttpClient($httpResponses), 'http://127.0.0.1:8090', 'token'),
        );
    }
}
