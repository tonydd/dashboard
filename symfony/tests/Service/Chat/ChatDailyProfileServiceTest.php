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
use App\Service\Chat\ChatDailyProfileService;
use App\Service\Chat\ChatMemoryService;
use App\Service\Chat\ChatMiddlewareClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatDailyProfileServiceTest extends TestCase
{
    private const NOON_PARIS = '2026-12-13 05:00';

    public function testConsolidatesTheDayIntoTheProfile(): void
    {
        $user = new DashboardUser('anthony');
        $conversation = $this->conversation($user, 12, 'Chaudière');
        $message = $this->assistantMessage($conversation, 'La chaudière est une Frisquet.', 'Chaudière Frisquet, entretien annuel.');

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->expects(self::once())
            ->method('findAssistantDoneBetween')
            ->with(self::isInstanceOf(\DateTimeImmutable::class), self::isInstanceOf(\DateTimeImmutable::class))
            ->willReturn([$message]);
        $messages->expects(self::never())->method('findBetweenForUserConversations');

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn(null);
        $stored = null;
        $profiles->expects(self::once())
            ->method('storeProfile')
            ->willReturnCallback(static function (DashboardUser $target, string $content) use (&$stored, $user): ChatUserProfile {
                $stored = $content;

                return new ChatUserProfile($user);
            });

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $response = $this->answer('{"profile": "Anthony chauffe sa maison au fioul."}');
        $service = $this->service([$response], $messages, $profiles, $em);

        self::assertSame(1, $service->consolidate($this->reference()));

        self::assertSame('Anthony chauffe sa maison au fioul.', $stored);
        $body = json_decode($response->getRequestOptions()['body'], true);
        self::assertSame('deep', $body['level'], 'Raisonnement activé (profil deep) pour la consolidation nocturne.');
        $userContent = $body['messages'][1]['content'];
        self::assertStringContainsString('Profil actuel de l\'utilisateur :', $userContent);
        self::assertStringContainsString('Journée du 12/12/2026', $userContent, 'Fenêtre 00:00-00:00 Europe/Paris sur la journée écoulée.');
        self::assertStringContainsString('- conversation #12 « Chaudière » : Chaudière Frisquet, entretien annuel.', $userContent);
        self::assertStringNotContainsString('La chaudière est une Frisquet.', $userContent, 'Le condensé n\'envoie pas les messages complets.');
    }

    public function testReadsConversationDetailsWhenTheDigestIsNotEnough(): void
    {
        $user = new DashboardUser('anthony');
        $conversation = $this->conversation($user, 12, 'Chaudière');
        $message = $this->assistantMessage($conversation, 'La chaudière est une Frisquet.', 'Échange sur la chaudière.');

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('findAssistantDoneBetween')->willReturn([$message]);
        $messages->expects(self::once())
            ->method('findBetweenForUserConversations')
            ->with($user, [12], self::isInstanceOf(\DateTimeImmutable::class), self::isInstanceOf(\DateTimeImmutable::class))
            ->willReturn([
                $this->userMessage($conversation, 'Quelle est ma chaudière ?'),
                $message,
            ]);

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn(null);
        $stored = null;
        $profiles->expects(self::once())
            ->method('storeProfile')
            ->willReturnCallback(static function (DashboardUser $target, string $content) use (&$stored, $user): ChatUserProfile {
                $stored = $content;

                return new ChatUserProfile($user);
            });

        $em = $this->createMock(EntityManagerInterface::class);
        $first = $this->answer('{"read": [12]}');
        $second = $this->answer('{"profile": "Chaudière Frisquet."}');
        $service = $this->service([$first, $second], $messages, $profiles, $em);

        self::assertSame(1, $service->consolidate($this->reference()));

        self::assertSame('Chaudière Frisquet.', $stored);
        $body = json_decode($second->getRequestOptions()['body'], true);
        $userContent = $body['messages'][1]['content'];
        self::assertStringContainsString('DÉTAIL DES CONVERSATIONS DEMANDÉES', $userContent);
        self::assertStringContainsString('user : Quelle est ma chaudière ?', $userContent, 'La question complète est fournie à la demande.');
        self::assertStringContainsString('assistant : La chaudière est une Frisquet.', $userContent);
    }

    public function testUnreadableConversationIdCostsTheReadingRoundButStillConcludes(): void
    {
        $user = new DashboardUser('anthony');
        $conversation = $this->conversation($user, 12, 'Chaudière');
        $message = $this->assistantMessage($conversation, 'Réponse.', 'Résumé.');

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('findAssistantDoneBetween')->willReturn([$message]);
        // Identifiant halluciné ou appartenant à un autre compte : aucun message.
        $messages->expects(self::once())->method('findBetweenForUserConversations')->willReturn([]);

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn(null);
        $profiles->expects(self::once())->method('storeProfile')->willReturn(new ChatUserProfile($user));

        $em = $this->createMock(EntityManagerInterface::class);
        $first = $this->answer('{"read": [99]}');
        $second = $this->answer('{"profile": "Profil conclu sans extrait."}');
        $service = $this->service([$first, $second], $messages, $profiles, $em);

        self::assertSame(1, $service->consolidate($this->reference()));

        $body = json_decode($second->getRequestOptions()['body'], true);
        self::assertStringContainsString('Aucun message lisible pour les conversations demandées', $body['messages'][1]['content']);
    }

    public function testStopsAfterOneReadingRound(): void
    {
        $user = new DashboardUser('anthony');
        $conversation = $this->conversation($user, 12, 'Chaudière');
        $message = $this->assistantMessage($conversation, 'Réponse.', 'Résumé.');

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('findAssistantDoneBetween')->willReturn([$message]);
        $messages->expects(self::once())->method('findBetweenForUserConversations')
            ->willReturn([$this->userMessage($conversation, 'Question ?')]);

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn(null);
        $profiles->expects(self::never())->method('storeProfile');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');
        $first = $this->answer('{"read": [12]}');
        $second = $this->answer('{"read": [12]}');
        $service = $this->service([$first, $second], $messages, $profiles, $em);

        self::assertSame(0, $service->consolidate($this->reference()), 'Deux demandes de lecture : le profil reste en l\'état.');
    }

    public function testCapsTheStoredProfileAtTheInjectionLimit(): void
    {
        $user = new DashboardUser('anthony');
        $conversation = $this->conversation($user, 12, 'Chaudière');
        $message = $this->assistantMessage($conversation, 'Réponse.', 'Résumé.');
        $long = str_repeat('a', ChatMemoryService::PROFILE_MAX_CHARS + 300);

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('findAssistantDoneBetween')->willReturn([$message]);

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn(null);
        $profiles->expects(self::once())->method('storeProfile')
            ->with($user, mb_substr($long, 0, ChatMemoryService::PROFILE_MAX_CHARS))
            ->willReturn(new ChatUserProfile($user));

        $service = $this->service([$this->answer(json_encode(['profile' => $long]))], $messages, $profiles);
        self::assertSame(1, $service->consolidate($this->reference()));
    }

    public function testLeavesTheProfileUntouchedWhenTheAnswerIsNotJson(): void
    {
        $user = new DashboardUser('anthony');
        $conversation = $this->conversation($user, 12, 'Chaudière');
        $message = $this->assistantMessage($conversation, 'Réponse.', 'Résumé.');

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('findAssistantDoneBetween')->willReturn([$message]);

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn(null);
        $profiles->expects(self::never())->method('storeProfile');

        $service = $this->service([$this->answer('Je ne sais pas trop quoi dire.')], $messages, $profiles);

        self::assertSame(0, $service->consolidate($this->reference()));
    }

    public function testSurvivesABusyMiddleware(): void
    {
        $user = new DashboardUser('anthony');
        $conversation = $this->conversation($user, 12, 'Chaudière');
        $message = $this->assistantMessage($conversation, 'Réponse.', 'Résumé.');

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('findAssistantDoneBetween')->willReturn([$message]);

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn(null);
        $profiles->expects(self::never())->method('storeProfile');

        $busy = new MockResponse('{"error": "busy"}', ['http_code' => 409]);
        $service = $this->service([$busy], $messages, $profiles);

        self::assertSame(0, $service->consolidate($this->reference()), 'Middleware occupé : aucun profil réécrit, aucune exception.');
    }

    private function reference(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOON_PARIS, new \DateTimeZone('Europe/Paris'));
    }

    /** @param MockResponse[] $responses */
    private function service(
        array $responses,
        ChatMessageRepository $messages,
        ChatUserProfileRepository $profiles,
        ?EntityManagerInterface $em = null,
    ): ChatDailyProfileService {
        return new ChatDailyProfileService(
            $messages,
            $profiles,
            new ChatMiddlewareClient(new MockHttpClient($responses), 'http://127.0.0.1:8090', 'token'),
            $em ?? $this->createMock(EntityManagerInterface::class),
            new NullLogger(),
        );
    }

    private function answer(string $content): MockResponse
    {
        return new MockResponse(json_encode(['choices' => [['message' => ['content' => $content]]]]));
    }

    private function conversation(DashboardUser $user, int $id, string $title): ChatConversation
    {
        $conversation = (new ChatConversation())->setUser($user)->setTitle($title);
        (new \ReflectionProperty(ChatConversation::class, 'id'))->setValue($conversation, $id);

        return $conversation;
    }

    private function assistantMessage(ChatConversation $conversation, string $content, string $summary): ChatMessage
    {
        $message = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent($content);
        $message->setSummary($summary);

        return $message;
    }

    private function userMessage(ChatConversation $conversation, string $content): ChatMessage
    {
        return (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::User)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent($content);
    }
}
