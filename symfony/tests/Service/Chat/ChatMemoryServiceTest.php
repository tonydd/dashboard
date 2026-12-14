<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\ChatUserProfile;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatMemoryServiceTest extends TestCase
{
    /** Dépôt de profils mocké par profiledUser() et injecté au service suivant. */
    private ?ChatUserProfileRepository $profilesForNextService = null;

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

    public function testSummarizeCountsFailedAttemptsAndAbandonsAtMaxAttempts(): void
    {
        $message = $this->assistantMessage('Réponse');
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        // Backend local occupé : l'appel échoue, rien n'est résumé.
        $service = $this->buildService([new MockResponse('busy', ['http_code' => 409])], null, null, $logger);
        $service->summarize($message);

        self::assertSame(1, $message->getSummaryAttempts(), 'Un échec incrémente le compteur.');
        self::assertNull($message->getSummary());
        self::assertCount(1, $logger->records);
        self::assertSame(1, $logger->records[0]['context']['attempts']);

        // Dernière tentative autorisée : le message est abandonné, le sweep ne le reprendra plus.
        $message->setSummaryAttempts(ChatMessageRepository::MAX_SUMMARY_ATTEMPTS - 1);
        $this->buildService([new MockResponse('busy', ['http_code' => 409])], null, null, $logger)->summarize($message);

        self::assertSame(ChatMessageRepository::MAX_SUMMARY_ATTEMPTS, $message->getSummaryAttempts());
        $last = $logger->records[count($logger->records) - 1];
        self::assertStringContainsString('abandonné', $last['message'], 'Au plafond, le log annonce l\'abandon au lieu d\'un nouveau passage du sweep.');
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

    public function testFindRelevantMemoriesMatchesPluralAndAccents(): void
    {
        // « chaudières » (pluriel) doit retrouver le mot-clé « chaudière », et
        // « electricite » sans accents retrouver « électricité ».
        $user = new DashboardUser('memory-norm-user');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $candidate = (new ChatMessage())->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)->setStatus(ChatMessageStatus::Done)
            ->setContent('x')->setSummary('résumé chaudière')->setKeywords(['chaudière', 'électricité']);
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('searchKeywords')->willReturn([$candidate]);
        $service = $this->buildService([], $repository);

        $memories = $service->findRelevantMemories($user, 'mes chaudières et mon abonnement electricite ?');

        self::assertCount(1, $memories);
        self::assertSame('résumé chaudière', $memories[0]['summary']);
    }

    public function testFindRelevantMemoriesFavorsRecentAtEqualKeywords(): void
    {
        $user = new DashboardUser('memory-recency-user');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $mk = static function (\DateTimeImmutable $finishedAt) use ($conversation): ChatMessage {
            return (new ChatMessage())->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)->setStatus(ChatMessageStatus::Done)
                ->setContent('x')->setSummary('résumé du '.$finishedAt->format('Y-m-d'))
                ->setKeywords(['chaudière'])->setFinishedAt($finishedAt);
        };
        $candidates = [$mk(new \DateTimeImmutable('-60 days')), $mk(new \DateTimeImmutable('-1 day'))];
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('searchKeywords')->willReturn($candidates);
        $service = $this->buildService([], $repository);

        $memories = $service->findRelevantMemories($user, 'la chaudière ?');

        self::assertSame('résumé du '.(new \DateTimeImmutable('-1 day'))->format('Y-m-d'), $memories[0]['summary'], 'Échange récent avant ancien à mots-clés égaux.');
        self::assertStringContainsString((new \DateTimeImmutable('-1 day'))->format('d/m/Y'), (string) $memories[0]['date'], 'Date de l\'échange renvoyée pour le prompt.');
    }

    public function testFindSimilarConversationsDedupesKeepsBestScoreAndExcludesCurrentAndArchived(): void
    {
        $user = new DashboardUser('similar-user');
        $conversations = [
            (new ChatConversation())->setUser($user)->setTitle('Chaudière')->setUpdatedAt(new \DateTimeImmutable('2025-01-02')),
            (new ChatConversation())->setUser($user)->setTitle('Météo')->setUpdatedAt(new \DateTimeImmutable('2025-01-01')),
            (new ChatConversation())->setUser($user)->setTitle('Archivée')->setArchived(true)->setUpdatedAt(new \DateTimeImmutable('2025-01-01')),
        ];
        // Simule l'auto-increment manquant en mémoire (clé du dédoublonnage).
        $ids = [11, 22, 33];
        $settle = static function (ChatConversation $conversation, int $id): ChatConversation {
            $ref = new \ReflectionProperty(ChatConversation::class, 'id');
            $ref->setAccessible(true);
            $ref->setValue($conversation, $id);

            return $conversation;
        };
        foreach ($conversations as $i => $conversation) {
            $settle($conversation, $ids[$i]);
        }

        $mk = static function (ChatConversation $conversation, array $keywords): ChatMessage {
            return (new ChatMessage())->setConversation($conversation)
                ->setRole(ChatMessageRole::Assistant)->setStatus(ChatMessageStatus::Done)
                ->setContent('x')->setSummary('résumé')->setKeywords($keywords);
        };

        $candidates = [
            $mk($conversations[0], ['chaudière', 'chauffage']),          // score 2
            $mk($conversations[0], ['chaudière']),                       // même conversation, score 1 (perdu au dédoublonnage)
            $mk($conversations[1], ['météo', 'chaudière']),              // score 1, conversation différente
            $mk($conversations[2], ['chaudière', 'chauffage', 'météo']), // archivée : ignorée
        ];
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('searchKeywords')->willReturn($candidates);
        $service = $this->buildService([], $repository);

        $similar = $service->findSimilarConversations($user, 'Comment fonctionne la chaudière et le chauffage ?');

        self::assertCount(2, $similar);
        self::assertSame(11, $similar[0]['id']);
        self::assertSame('Chaudière', $similar[0]['title']);
        self::assertSame(2, $similar[0]['score']);
        self::assertSame(22, $similar[1]['id']);
        self::assertEquals(new \DateTimeImmutable('2025-01-01'), $similar[1]['updatedAt']);

        // Conversation courante exclue, idem pour l'archivée seule correspondante.
        $rest = $service->findSimilarConversations($user, 'chaudière', 11);
        self::assertSame([22], array_column($rest, 'id'), 'La conversation courante est exclue.');
        self::assertSame([11], array_column($service->findSimilarConversations($user, 'chauffage'), 'id'), 'La conversation archivée est exclue.');
        self::assertSame([], $service->findSimilarConversations($user, 'Et ? Ou si !'));
    }

    public function testBuildMemorySectionFormatsAndTruncates(): void
    {
        $service = $this->buildService([]);
        self::assertSame('', $service->buildMemorySection([]));

        $long = str_repeat('a', 500);
        $section = $service->buildMemorySection([
            ['summary' => 'Court.', 'keywords' => [], 'score' => 2, 'date' => '01/12/2025'],
            ['summary' => $long, 'keywords' => [], 'score' => 1],
        ]);

        self::assertStringStartsWith(ChatMemoryService::MEMORY_SECTION_HEADER, $section);
        self::assertStringContainsString('- [01/12/2025] Court.', $section, 'Date de l\'échange en préfixe de ligne.');
        self::assertStringContainsString('…', $section, 'Résumé tronqué à ~300 caractères.');
        $lines = explode("\n", $section);
        self::assertLessThanOrEqual(303, mb_strlen($lines[2] ?? ''), 'Ligne tronquée : 2 tirets + 300 caractères + ellipse.');
    }

    public function testSummarizeNeverWritesTheUserProfile(): void
    {
        // Le profil n'a qu'un écrivain : la consolidation nocturne
        // (ChatDailyProfileService). Un champ profile renvoyé ici est ignoré.
        $message = $this->assistantMessage('Réponse sur Lyon');
        $payload = json_encode(['summary' => 'Résumé.', 'keywords' => ['lyon'], 'profile' => 'Habite à Lyon.']);
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->expects(self::never())->method('storeProfile');
        $service = $this->buildService([new MockResponse(json_encode(['choices' => [['message' => ['content' => $payload]]]]))], null, $profiles);

        $service->summarize($message);

        self::assertSame('Résumé.', $message->getSummary());
        self::assertSame(['lyon'], $message->getKeywords());
    }

    public function testSummarizeSendsQuestionAndReplyWithoutTheProfile(): void
    {
        $user = new DashboardUser('input-user');
        $conversation = (new ChatConversation())->setUser($user);
        $question = (new ChatMessage())
            ->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Quelle est ma chaudière ?');
        $assistant = (new ChatMessage())
            ->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setStatus(ChatMessageStatus::Done)
            ->setContent('Une Frisquet.');

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('findLastUserMessageBefore')->willReturn($question);
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->expects(self::never())->method('findProfile');
        $payload = json_encode(['summary' => 'Résumé.', 'keywords' => ['x']]);
        $response = new MockResponse(json_encode(['choices' => [['message' => ['content' => $payload]]]]));
        $service = new ChatMemoryService(
            $this->createMock(EntityManagerInterface::class),
            $messages,
            $profiles,
            new ChatMiddlewareClient(new MockHttpClient([$response]), 'http://127.0.0.1:8090', 'token'),
            new NullLogger(),
        );

        $service->summarize($assistant);

        $body = json_decode($response->getRequestOptions()['body'], true);
        $input = $body['messages'][1]['content'] ?? '';
        self::assertStringContainsString('Quelle est ma chaudière ?', $input, 'La question d\'origine est envoyée au LLM.');
        self::assertStringContainsString('Une Frisquet.', $input, 'La réponse de l\'assistant est envoyée au LLM.');
        self::assertStringNotContainsString('Profil actuel', $input, 'Le profil ne passe plus par le summarize par message.');
    }

    public function testBuildProfileSectionReturnsEmptyWithoutProfile(): void
    {
        $service = $this->buildService([]);
        self::assertSame('', $service->buildProfileSection(new DashboardUser('no-profile')));
    }

    public function testBuildProfileSectionFormatsProfile(): void
    {
        $user = new DashboardUser('profiled');
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn((new ChatUserProfile($user))->setProfile('Habite à Lyon.'));
        $service = $this->buildService([], null, $profiles);

        self::assertSame("Profil utilisateur :\nHabite à Lyon.", $service->buildProfileSection($user));
    }

    /* ----- buildRelevantProfileSection : profil filtré sur la question ----- */

    public function testBuildRelevantProfileSectionKeepsOnlyLinesSharingAWordWithTheQuestion(): void
    {
        $profile = "La maison est chauffée par une pompe à chaleur.\nLe véhicule est une Citroën électrique.\nLa chaudière à condensation a été installée en 2023.";
        $user = $this->profiledUser($profile, true);

        $section = $this->service()->buildRelevantProfileSection($user, 'Comment entretenir ma chaudière ?');

        self::assertStringStartsWith(ChatMemoryService::PROFILE_SECTION_HEADER, $section);
        self::assertStringContainsString('La chaudière à condensation', $section);
        self::assertStringNotContainsString('pompe à chaleur', $section, 'Ligne sans mot partagé avec la question : écartée.');
        self::assertStringNotContainsString('Citroën', $section, 'Ligne sans mot partagé avec la question : écartée.');
    }

    public function testBuildRelevantProfileSectionReturnsEmptyWithoutRelevantLine(): void
    {
        $user = $this->profiledUser('Habite à Lyon, près des quais.', true);

        $section = $this->service()->buildRelevantProfileSection($user, 'Quelle est la capitale du Japon ?');

        self::assertSame('', $section, 'Aucune ligne ne partage un mot significatif : section vide.');
    }

    public function testBuildRelevantProfileSectionReturnsEmptyWhenQuestionHasNoSignificantWord(): void
    {
        $user = $this->profiledUser('Habite à Lyon avec une chaudière.', true);

        $section = $this->service()->buildRelevantProfileSection($user, 'ok');

        // « ok » n'a aucun mot significatif (≥ 4 caractères) : section vide.
        self::assertSame('', $section);
    }

    public function testBuildRelevantProfileSectionReturnsEmptyWithoutProfile(): void
    {
        $user = $this->profiledUser('', false);

        $section = $this->service()->buildRelevantProfileSection($user, 'Comment entretenir ma chaudière ?');

        self::assertSame('', $section, 'Sans profil extrait : section vide.');
    }

    public function testBuildRelevantProfileSectionCapsAtMaxChars(): void
    {
        // Deux longues lignes pertinentes : la 2e ne tient plus dans le plafond.
        $line1 = 'Chaudière : '.str_repeat('a', 700);
        $line2 = 'Chaudière et chauffage : '.str_repeat('b', 400);
        $user = $this->profiledUser($line1."\n".$line2, true);

        $section = $this->service()->buildRelevantProfileSection($user, 'Comment régler la chaudière ?');

        self::assertLessThanOrEqual(ChatMemoryService::PROFILE_RELEVANT_MAX_CHARS + 30, mb_strlen($section), 'Section plafonnée (plafond + en-tête/énumération).');
        self::assertStringContainsString('Chaudière :', $section, 'La première ligne pertinente est conservée.');
        self::assertStringNotContainsString('bbbb', $section, 'La ligne qui dépasserait le plafond est écartée.');
    }

    /**
     * Utilisateur avec un profil extrait (ou non) branché sur le profil mocké.
     */
    private function profiledUser(string $profile, bool $withProfile): DashboardUser
    {
        $user = new DashboardUser('profile-user');
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        if ($withProfile) {
            $profiles->method('findProfile')->willReturn((new ChatUserProfile($user))->setProfile($profile));
        }

        $this->profilesForNextService = $profiles;

        return $user;
    }

    /** Service de mémoire : utilise les profiles mockés par profiledUser(). */
    private function service(): ChatMemoryService
    {
        return $this->buildService([], null, $this->profilesForNextService);
    }

    /** @param MockResponse[] $responses */
    private function buildService(array $responses, ?ChatMessageRepository $repository = null, ?ChatUserProfileRepository $profiles = null, ?LoggerInterface $logger = null): ChatMemoryService
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('flush');
        $httpClient = new MockHttpClient($responses);

        return new ChatMemoryService(
            $em,
            $repository ?? $this->createMock(ChatMessageRepository::class),
            $profiles ?? $this->createMock(ChatUserProfileRepository::class),
            new ChatMiddlewareClient($httpClient, 'http://127.0.0.1:8090', 'token'),
            $logger ?? new NullLogger(),
        );
    }

    private function assistantMessage(string $content): ChatMessage
    {
        return (new ChatMessage())
            ->setConversation((new ChatConversation())->setUser(new DashboardUser('memory-user')))
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent($content);
    }
}
