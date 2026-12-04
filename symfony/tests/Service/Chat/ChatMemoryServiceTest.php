<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Repository\ChatMessageRepository;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatMemoryServiceTest extends TestCase
{
    public function testExtractSignificantWordsFiltersStopwordsShortWordsAndDuplicates(): void
    {
        $service = $this->buildService([]);
        $words = $service->extractSignificantWords('Et pour la température de la maison ? La température, donc !');
        self::assertContains('température', $words);
        self::assertContains('maison', $words);
        self::assertNotContains('pour', $words, 'Stopword filtré.');
        self::assertNotContains('et', $words, 'Trop court (< 4 caractères).');
        self::assertNotContains('la', $words);
        self::assertSame($words, array_unique($words), 'Pas de doublons.');
    }

    public function testSummarizePersistsSummaryKeywordsAndRenamesDefaultTitle(): void
    {
        $message = $this->assistantMessage('Réponse sur la chaudière');
        $payload = json_encode(['summary' => 'La chaudière chauffe bien.', 'keywords' => ['chaudière', 'chauffage'], 'title' => 'Entretien de la chaudière']);
        $service = $this->buildService([new MockResponse(json_encode(['choices' => [['message' => ['content' => $payload]]]]))]);

        $service->summarize($message);

        self::assertSame('La chaudière chauffe bien.', $message->getSummary());
        self::assertSame(['chaudière', 'chauffage'], $message->getKeywords());
        self::assertSame('Entretien de la chaudière', $message->getConversation()->getTitle(), 'Titre par défaut remplacé par le titre généré.');
    }

    public function testSummarizeNeverOverwritesCustomTitle(): void
    {
        $message = $this->assistantMessage('Réponse');
        $message->getConversation()->setTitle('Mon titre perso');
        $payload = json_encode(['summary' => 'Résumé.', 'keywords' => ['x'], 'title' => 'Titre généré']);
        $service = $this->buildService([new MockResponse(json_encode(['choices' => [['message' => ['content' => $payload]]]]))]);

        $service->summarize($message);

        self::assertSame('Mon titre perso', $message->getConversation()->getTitle(), 'Un titre personnalisé n’est jamais écrasé.');
    }

    public function testSummarizeWithoutTitleKeepsDefaultTitle(): void
    {
        // Rétrocompat : ancien prompt en cache côté llama.cpp sans champ title.
        $message = $this->assistantMessage('Réponse');
        $payload = json_encode(['summary' => 'Résumé.', 'keywords' => ['x']]);
        $service = $this->buildService([new MockResponse(json_encode(['choices' => [['message' => ['content' => $payload]]]]))]);

        $service->summarize($message);

        self::assertSame('Résumé.', $message->getSummary());
        self::assertSame(ChatConversation::DEFAULT_TITLE, $message->getConversation()->getTitle());
    }

    public function testSummarizeToleratesFencedJsonBlock(): void
    {
        $message = $this->assistantMessage('Réponse');
        $content = "```json\n{\"summary\": \"Résumé.\", \"keywords\": [\"thermostat\"]}\n```";
        $service = $this->buildService([new MockResponse(json_encode(['choices' => [['message' => ['content' => $content]]]]))]);

        $service->summarize($message);

        self::assertSame('Résumé.', $message->getSummary());
        self::assertSame(['thermostat'], $message->getKeywords());
    }

    public function testSummarizeLeavesFieldsNullOnInvalidJsonOrMiddlewareError(): void
    {
        $message = $this->assistantMessage('Réponse');
        $service = $this->buildService([
            new MockResponse(json_encode(['choices' => [['message' => ['content' => 'pas du json']]]])),
        ]);
        $service->summarize($message);
        self::assertNull($message->getSummary());
        self::assertNull($message->getKeywords());

        $message2 = $this->assistantMessage('Réponse 2');
        $service2 = $this->buildService([new MockResponse('busy', ['http_code' => 409])]);
        $service2->summarize($message2);
        self::assertNull($message2->getSummary(), 'Échec middleware : champs laissés à null, le sweep retentera.');
    }

    public function testFindRelevantMemoriesScoresByCommonKeywordsAndCapsAtMax(): void
    {
        $user = new DashboardUser('memory-user');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');

        $mk = static function (string $summary, array $keywords) use ($conversation): ChatMessage {
            return (new ChatMessage())->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)->setStatus(ChatMessageStatus::Done)
                ->setContent('x')->setSummary($summary)->setKeywords($keywords);
        };
        $candidates = [
            $mk('résumé chauffage', ['chaudière', 'chauffage']),
            $mk('résumé météo', ['météo', 'pluie']),
            $mk('résumé mixte', ['chaudière', 'météo', 'pluie']),
            $mk('résumé autre', ['jardinage', 'potager']),
        ];

        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('searchKeywords')->willReturn($candidates);
        $service = $this->buildService([], $repository);

        $memories = $service->findRelevantMemories($user, 'Et pour la chaudière et la météo dehors ?');

        self::assertCount(3, $memories, 'Maximum 3 mémoires.');
        self::assertSame('résumé mixte', $memories[0]['summary'], 'Score le plus élevé en premier.');
        self::assertSame(2, $memories[0]['score']);
        self::assertSame('résumé chauffage', $memories[1]['summary']);
        self::assertSame('résumé météo', $memories[2]['summary']);
    }

    public function testFindRelevantMemoriesReturnsEmptyWhenNoSignificantWord(): void
    {
        $service = $this->buildService([]);
        self::assertSame([], $service->findRelevantMemories(new DashboardUser('u'), 'Et ? Ou si !'));
    }

    public function testBuildMemorySectionFormatsAndTruncates(): void
    {
        $service = $this->buildService([]);
        self::assertSame('', $service->buildMemorySection([]));

        $long = str_repeat('a', 500);
        $section = $service->buildMemorySection([
            ['summary' => 'Court.', 'keywords' => [], 'score' => 2],
            ['summary' => $long, 'keywords' => [], 'score' => 1],
        ]);

        self::assertStringStartsWith('Mémoire (déjà connu) :', $section);
        self::assertStringContainsString('- Court.', $section);
        self::assertStringContainsString('…', $section, 'Résumé tronqué à ~300 caractères.');
        $lines = explode("\n", $section);
        self::assertLessThanOrEqual(303, mb_strlen($lines[2] ?? ''), 'Ligne tronquée : 2 tirets + 300 caractères + ellipse.');
    }

    /** @param MockResponse[] $responses */
    private function buildService(array $responses, ?ChatMessageRepository $repository = null): ChatMemoryService
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('flush');
        $httpClient = new MockHttpClient($responses);

        return new ChatMemoryService(
            $em,
            $repository ?? $this->createMock(ChatMessageRepository::class),
            new ChatMiddlewareClient($httpClient, 'http://127.0.0.1:8090', 'token'),
        );
    }

    private function assistantMessage(string $content): ChatMessage
    {
        return (new ChatMessage())
            ->setConversation(new ChatConversation())
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent($content);
    }
}
