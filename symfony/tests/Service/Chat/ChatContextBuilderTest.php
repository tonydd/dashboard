<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\ChatUserProfile;
use App\Enum\ChatContextScope;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use App\Entity\DashboardUser;
use App\Service\Chat\ChatContextBuilder;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use PHPUnit\Framework\TestCase;

final class ChatContextBuilderTest extends TestCase
{
    /** Libellé de la section mémoire, tel qu'ajouté au prompt (cf. ChatMemoryService). */
    private const MEMORY_HEADER = ChatMemoryService::MEMORY_SECTION_HEADER;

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
        self::assertStringContainsString(self::MEMORY_HEADER, $prompt[0]['content'], 'Section mémoire injectée après le system prompt.');
        self::assertStringContainsString('La chaudière chauffe bien.', $prompt[0]['content']);
        self::assertCount(4, $prompt);
    }

    public function testBuildInjectsProfileSectionBeforeMemorySection(): void
    {
        $user = new DashboardUser('profiled');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $messages = [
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
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn((new ChatUserProfile($user))->setProfile('Habite à Lyon, préfère les réponses courtes.'));

        $prompt = (new ChatContextBuilder($repository, $this->memoryService($memoryRepository, $profiles)))->build($conversation, $user);

        $system = $prompt[0]['content'];
        self::assertStringContainsString('Profil utilisateur :', $system, 'Section profil injectée.');
        self::assertStringContainsString('Habite à Lyon, préfère les réponses courtes.', $system);
        self::assertStringContainsString(self::MEMORY_HEADER, $system, 'Section mémoire toujours injectée.');
        self::assertLessThan(
            mb_strpos($system, self::MEMORY_HEADER),
            mb_strpos($system, 'Profil utilisateur'),
            'Le profil (stable) précède la mémoire (variable) dans le system prompt.',
        );
    }

    public function testBuildWithoutProfileKeepsMemoryOnly(): void
    {
        $user = new DashboardUser('unprofiled');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Et pour la chaudière ?'),
        ];
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);

        $prompt = (new ChatContextBuilder($repository, $this->memoryService()))->build($conversation, $user);

        self::assertStringNotContainsString('Profil utilisateur', $prompt[0]['content'], 'Pas de section profil sans profil extrait.');
    }

    public function testBuildSynthesisInjectsProfileSectionInTheSystemPrompt(): void
    {
        $user = new DashboardUser('synth-profile-user');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Question')->setStatus(ChatMessageStatus::Done),
        ]);
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn((new ChatUserProfile($user))->setProfile('Préfère le français.'));

        $builder = new ChatContextBuilder($repository, $this->memoryService(null, $profiles));

        $prompt = $builder->buildSynthesis('System prompt', $conversation, $user, 'Question', 20);

        // Le profil est durable (consolidation nocturne) : il appartient au
        // préfixe [system] réutilisé par le cache KV, derrière la constante du
        // mode qui reste le préfixe commun à tous les utilisateurs.
        $system = $prompt[0]['content'];
        self::assertStringStartsWith('System prompt', $system, 'La constante du mode reste en tête du system.');
        self::assertStringContainsString('Profil utilisateur :', $system);
        self::assertStringContainsString('Préfère le français.', $system);

        $last = $prompt[array_key_last($prompt)];
        self::assertSame('user', $last['role']);
        self::assertSame('Question', $last['content'], 'Le message user ne porte plus le profil.');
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
        self::assertStringNotContainsString('SOUVENIRS DE CONVERSATIONS', $prompt[0]['content'], 'Pas de mémoire sans utilisateur.');
    }

    public function testSystemPromptAlwaysForcesFrench(): void
    {
        $conversation = new ChatConversation();
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Bonjour, comment ça va ?'),
        ]);
        $builder = new ChatContextBuilder($repository, $this->memoryService());
        self::assertStringContainsString('Réponds impérativement en français.', $builder->build($conversation)[0]['content']);

        // Le Minichat est exclusivement francophone : même prompt pour une question en anglais.
        $conversationEn = new ChatConversation();
        $repositoryEn = $this->createMock(ChatMessageRepository::class);
        $repositoryEn->method('findByConversationOrdered')->willReturn([
            (new ChatMessage())->setConversation($conversationEn)->setRole(ChatMessageRole::User)->setContent('What is the weather like today?'),
        ]);
        $builderEn = new ChatContextBuilder($repositoryEn, $this->memoryService());
        self::assertStringContainsString('Réponds impérativement en français.', $builderEn->build($conversationEn)[0]['content']);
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

    private function memoryService(?ChatMessageRepository $repository = null, ?ChatUserProfileRepository $profiles = null, array $httpResponses = []): ChatMemoryService
    {
        $em = $this->createMock(EntityManagerInterface::class);

        return new ChatMemoryService(
            $em,
            $repository ?? $this->createMock(ChatMessageRepository::class),
            $profiles ?? $this->createMock(ChatUserProfileRepository::class),
            new ChatMiddlewareClient(new MockHttpClient($httpResponses), 'http://127.0.0.1:8090', 'token'),
            new \Psr\Log\NullLogger(),
        );
    }

    public function testBuildSynthesisRealTurnsReplaceLastUserNoDuplication(): void
    {
        $conversation = new ChatConversation();
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Question initiale')->setStatus(ChatMessageStatus::Done),
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('Réponse de l\'assistant.')->setStatus(ChatMessageStatus::Done),
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Peux-tu approfondir ?')->setStatus(ChatMessageStatus::Done),
        ];

        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);
        $builder = new ChatContextBuilder($repository, $this->memoryService());

        $prompt = $builder->buildSynthesis(
            'System prompt',
            $conversation,
            null,
            'LANGUE DE RÉPONSE IMPÉRATIVE : FRANÇAIS\n\nQUESTION :\nPeux-tu approfondir ?\n\nSOURCES ET EXTRAITS :\n(aucune source)',
            20,
        );

        // System + user initiale + assistant + user final (remplacement)
        self::assertCount(4, $prompt);
        self::assertSame('system', $prompt[0]['role']);
        self::assertSame('System prompt', $prompt[0]['content']);

        // Tours réels
        self::assertSame('user', $prompt[1]['role']);
        self::assertSame('Question initiale', $prompt[1]['content']);
        self::assertSame('assistant', $prompt[2]['role']);
        self::assertSame('Réponse de l\'assistant.', $prompt[2]['content']);

        // Dernier message = user avec le contenu fourni (pas de doublon)
        self::assertSame('user', $prompt[3]['role']);
        self::assertStringContainsString('Peux-tu approfondir ?', $prompt[3]['content']);
        self::assertStringContainsString('SOURCES ET EXTRAITS', $prompt[3]['content']);

        // La question courante n'est pas dupliquée dans les tours intermédiaires
        self::assertStringNotContainsString('Peux-tu approfondir ?', $prompt[1]['content']);
    }

    public function testBuildSynthesisIgnoresEmptyPendingAssistant(): void
    {
        $conversation = new ChatConversation();
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Question initiale')->setStatus(ChatMessageStatus::Done),
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('Réponse.')->setStatus(ChatMessageStatus::Done),
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Et ça ?')->setStatus(ChatMessageStatus::Done),
            // Assistant pending vide : doit être ignoré
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)->setContent('')->setStatus(ChatMessageStatus::Pending),
        ];

        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);
        $builder = new ChatContextBuilder($repository, $this->memoryService());

        $prompt = $builder->buildSynthesis(
            'System',
            $conversation,
            null,
            'Contenu final',
            20,
        );

        // System + user + assistant + user final (le pending vide est exclu)
        self::assertCount(4, $prompt);

        // Aucun contenu vide
        foreach ($prompt as $msg) {
            self::assertNotEmpty(trim($msg['content']), 'Aucun contenu vide.');
        }
    }

    public function testBuildSynthesisRespectsSlidingWindow(): void
    {
        $conversation = new ChatConversation();
        $messages = [];
        for ($i = 1; $i <= 9; ++$i) {
            $role = $i % 2 === 1 ? ChatMessageRole::User : ChatMessageRole::Assistant;
            $messages[] = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole($role)
                ->setContent("Message {$i}")
                ->setStatus(ChatMessageStatus::Done);
        }
        // Le dernier est un user (la question courante)
        self::assertSame(ChatMessageRole::User, $messages[array_key_last($messages)]->getRole());

        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);
        $builder = new ChatContextBuilder($repository, $this->memoryService());

        // Fenêtre de 4 messages
        $prompt = $builder->buildSynthesis('Sys', $conversation, null, 'Final', 4);

        // recentTurns avec window=4 : les 4 derniers messages (6, 7, 8, 9)
        // lastUserMessage = message 9 (remplacé par le bloc final, jamais dupliqué)
        // On garde 6, 7, 8 + le message final = 4 messages + system = 5
        self::assertCount(5, $prompt);
        self::assertSame('system', $prompt[0]['role']);
        self::assertSame('Message 6', $prompt[1]['content']);
        self::assertSame('Message 8', $prompt[3]['content']);
        self::assertSame('Final', $prompt[4]['content']);
    }

    public function testBuildSynthesisInjectsMemorySectionWithUser(): void
    {
        $user = new DashboardUser('synth-memory-user');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Et pour la chaudière ?')->setStatus(ChatMessageStatus::Done),
        ];

        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);

        $memoryRepository = $this->createMock(ChatMessageRepository::class);
        $memoryRepository->method('searchKeywords')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)
                ->setStatus(ChatMessageStatus::Done)->setContent('x')
                ->setSummary('La chaudière fonctionne bien.')->setKeywords(['chaudière']),
        ]);

        $builder = new ChatContextBuilder($repository, $this->memoryService($memoryRepository));

        $prompt = $builder->buildSynthesis(
            'System prompt',
            $conversation,
            $user,
            'Question',
            20,
        );

        self::assertSame('system', $prompt[0]['role']);
        // La mémoire dépend de la question courante : elle va en fin du message
        // user, pas dans le system, pour laisser [system + historique] en cache.
        self::assertStringNotContainsString(self::MEMORY_HEADER, $prompt[0]['content'], 'Mémoire hors du system prompt.');
        self::assertSame('user', $prompt[array_key_last($prompt)]['role']);
        self::assertStringStartsWith('Question', $prompt[array_key_last($prompt)]['content']);
        self::assertStringEndsWith('La chaudière fonctionne bien.', $prompt[array_key_last($prompt)]['content']);
        self::assertStringContainsString(self::MEMORY_HEADER, $prompt[array_key_last($prompt)]['content']);
    }

    public function testBuildSynthesisCachesTheProfileAndKeepsMemoryOutOfTheSystem(): void
    {
        $user = new DashboardUser('kv-user');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Et pour la chaudière ?')->setStatus(ChatMessageStatus::Done),
        ];
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn((new ChatUserProfile($user))->setProfile('Habite à Lyon.'));

        $builder = new ChatContextBuilder($repository, $this->memoryService($this->memoryRepository($conversation, 'La chaudière chauffe bien.'), $profiles));
        $first = $builder->buildSynthesis('System prompt', $conversation, $user, 'Question 1', 20);

        $builder = new ChatContextBuilder($repository, $this->memoryService($this->memoryRepository($conversation, 'Le portail grince.'), $profiles));
        $second = $builder->buildSynthesis('System prompt', $conversation, $user, 'Question 2', 20);

        // Même profil, mémoire différente : le préfixe [system + profil] reste
        // réutilisable par le cache de prompt llama.cpp.
        self::assertSame($first[0]['content'], $second[0]['content'], 'System identique octet pour octet malgré un changement de mémoire.');
        self::assertStringContainsString('Habite à Lyon.', $first[0]['content'], 'Le profil est dans le system, donc dans le préfixe mis en cache.');
        self::assertNotSame($first[1]['content'], $second[1]['content'], 'Seul le message user courant (question + mémoire) varie.');

        // Le profil réécrit la nuit change le system : une invalidation par
        // nuit et par utilisateur, plus une par tour comme avant.
        $rewrittenProfiles = $this->createMock(ChatUserProfileRepository::class);
        $rewrittenProfiles->method('findProfile')->willReturn((new ChatUserProfile($user))->setProfile('Habite à Lyon, préfère les réponses courtes.'));
        $third = (new ChatContextBuilder($repository, $this->memoryService($this->memoryRepository($conversation, 'La chaudière chauffe bien.'), $rewrittenProfiles)))
            ->buildSynthesis('System prompt', $conversation, $user, 'Question 3', 20);

        self::assertNotSame($first[0]['content'], $third[0]['content'], 'Le profil fait partie du préfixe : sa réécriture nocturne l\'invalide une fois.');
        self::assertStringContainsString('préfère les réponses courtes', $third[0]['content'], 'Profil courant dans le system.');
        self::assertStringNotContainsString('Profil utilisateur', $third[array_key_last($third)]['content'], 'La mémoire reste seule en fin de message user.');
    }

    private function memoryRepository(ChatConversation $conversation, string $summary): ChatMessageRepository
    {
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('searchKeywords')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)
                ->setStatus(ChatMessageStatus::Done)->setContent('x')
                ->setSummary($summary)->setKeywords(['chaudière']),
        ]);

        return $repository;
    }

    public function testBuildSynthesisNoMemorySectionWithoutUser(): void
    {
        $conversation = new ChatConversation();
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Bonjour')->setStatus(ChatMessageStatus::Done),
        ];

        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);
        $builder = new ChatContextBuilder($repository, $this->memoryService());

        $prompt = $builder->buildSynthesis(
            'System prompt',
            $conversation,
            null,
            'Question',
            20,
        );

        self::assertSame('system', $prompt[0]['role']);
        self::assertStringNotContainsString('SOUVENIRS DE CONVERSATIONS', $prompt[0]['content']);
        self::assertStringNotContainsString('déjà connu', $prompt[0]['content']);
    }

    /* ----- Portées du contexte (ChatContextScope) ----- */

    /**
     * Portée None (évaluateur de suffisance) : ni profil ni mémoire dans le
     * prompt de synthèse, contrairement au comportement par défaut (Full).
     */
    public function testBuildSynthesisScopeNoneOmitsProfileAndMemory(): void
    {
        $user = new DashboardUser('scope-none-user');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Et pour la chaudière ?'),
        ];
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn((new ChatUserProfile($user))->setProfile('Habite à Lyon.'));
        $memoryRepository = $this->createMock(ChatMessageRepository::class);
        $memoryRepository->method('searchKeywords')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)
                ->setStatus(ChatMessageStatus::Done)->setContent('x')
                ->setSummary('La chaudière chauffe bien.')->setKeywords(['chaudière']),
        ]);

        $builder = new ChatContextBuilder($repository, $this->memoryService($memoryRepository, $profiles));
        $prompt = $builder->buildSynthesis('System prompt', $conversation, $user, 'Question', 20, ChatContextScope::None);

        $system = $prompt[0]['content'];
        self::assertStringNotContainsString('Profil utilisateur :', $system, 'Portée None : pas de profil dans le system.');
        self::assertStringNotContainsString(self::MEMORY_HEADER, $system, 'Portée None : pas de mémoire dans le system.');
        $last = $prompt[array_key_last($prompt)];
        self::assertStringNotContainsString(self::MEMORY_HEADER, $last['content'], 'Portée None : pas de mémoire en fin de message user.');
        self::assertStringNotContainsString('Profil utilisateur :', $last['content'], 'Portée None : pas de profil en fin de message user.');
    }

    /**
     * Portée Relevant (rédacteur du pipeline) : seules les lignes du profil qui
     * partagent un mot avec la question sont transmises, et la mémoire
     * pertinente reste en fin de message user.
     */
    public function testBuildSynthesisScopeRelevantKeepsOnlyProfileLinesMatchingTheQuestion(): void
    {
        $user = new DashboardUser('scope-relevant-user');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Et pour la chaudière ?'),
        ];
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);

        $profile = "La maison est chauffée par une pompe à chaleur.\nLe véhicule est une Citroën électrique.\nLa chaudière à condensation a été installée en 2023.";
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn((new ChatUserProfile($user))->setProfile($profile));
        $memoryRepository = $this->createMock(ChatMessageRepository::class);
        $memoryRepository->method('searchKeywords')->willReturn([
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::Assistant)
                ->setStatus(ChatMessageStatus::Done)->setContent('x')
                ->setSummary('La chaudière chauffe bien.')->setKeywords(['chaudière']),
        ]);

        $builder = new ChatContextBuilder($repository, $this->memoryService($memoryRepository, $profiles));
        $prompt = $builder->buildSynthesis('System prompt', $conversation, $user, 'Question', 20, ChatContextScope::Relevant);

        $system = $prompt[0]['content'];
        self::assertStringContainsString('La chaudière à condensation a été installée en 2023.', $system, 'Portée Relevant : la ligne du profil qui touche la question est conservée.');
        self::assertStringNotContainsString('pompe à chaleur', $system, 'Portée Relevant : les lignes hors sujet sont écartées.');
        self::assertStringNotContainsString('Citroën', $system, 'Portée Relevant : les lignes hors sujet sont écartées.');

        $last = $prompt[array_key_last($prompt)];
        self::assertStringContainsString(self::MEMORY_HEADER, $last['content'], 'La mémoire pertinente reste en fin de message user.');
        self::assertStringContainsString('La chaudière chauffe bien.', $last['content']);
    }

    /**
     * Personnalisation utile (test D) : pour une question serveur, le profil
     * pertinent garde la ligne matérielle qui la touche (matériel, RAM, OS,
     * outils) et écarte les préférences sans rapport ; aucune mémoire ne
     * correspond, donc aucune information personnelle superflue n'est envoyée.
     */
    public function testProfilPertinentQuestionServeurGardeLeMateriel(): void
    {
        $user = new DashboardUser('scope-relevant-user');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('t');
        $messages = [
            (new ChatMessage())->setConversation($conversation)->setRole(ChatMessageRole::User)->setContent('Quel modèle serait le plus adapté à mon serveur ?'),
        ];
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->method('findByConversationOrdered')->willReturn($messages);

        $profile = "Serveur LLM local : Intel i5-8650U, 12 Go de RAM, sous Debian, avec llama.cpp.\nPréfère les balades en forêt le week-end.";
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn((new ChatUserProfile($user))->setProfile($profile));
        $memoryRepository = $this->createMock(ChatMessageRepository::class);
        $memoryRepository->method('searchKeywords')->willReturn([]);

        $builder = new ChatContextBuilder($repository, $this->memoryService($memoryRepository, $profiles));
        $prompt = $builder->buildSynthesis('System prompt', $conversation, $user, 'Question', 20, ChatContextScope::Relevant);

        $system = $prompt[0]['content'];
        self::assertStringContainsString('Intel i5-8650U', $system, 'La ligne du profil qui touche la question est conservée.');
        self::assertStringContainsString('llama.cpp', $system, 'Le contexte technique du profil est transmis.');
        self::assertStringNotContainsString('balades en forêt', $system, 'Les lignes hors sujet sont écartées.');

        $last = $prompt[array_key_last($prompt)];
        self::assertStringNotContainsString(self::MEMORY_HEADER, $last['content'], 'Aucune mémoire : rien à réutiliser pour cette portée.');
    }
}
