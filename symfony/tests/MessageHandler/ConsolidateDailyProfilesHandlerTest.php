<?php

namespace App\Tests\MessageHandler;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\ChatUserProfile;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Message\ConsolidateDailyProfilesMessage;
use App\MessageHandler\ConsolidateDailyProfilesHandler;
use App\Repository\ChatMessageRepository;
use App\Repository\ChatUserProfileRepository;
use App\Service\Chat\ChatDailyProfileService;
use App\Service\Chat\ChatMiddlewareClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ConsolidateDailyProfilesHandlerTest extends TestCase
{
    public function testRunsTheNightlyConsolidation(): void
    {
        $user = new DashboardUser('anthony');
        $conversation = (new ChatConversation())->setUser($user)->setTitle('Chaudière');
        (new \ReflectionProperty(ChatConversation::class, 'id'))->setValue($conversation, 12);
        $message = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent('Une Frisquet.');
        $message->setSummary('Échange sur la chaudière.');

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('findAssistantDoneBetween')->willReturn([$message]);

        $stored = null;
        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn(null);
        $profiles->method('storeProfile')
            ->willReturnCallback(static function (DashboardUser $target, string $content) use (&$stored, $user): ChatUserProfile {
                $stored = $content;

                return new ChatUserProfile($user);
            });

        $response = new MockResponse(json_encode(['choices' => [['message' => ['content' => '{"profile": "Chaudière Frisquet."}']]]]));

        $this->handler([$response], $messages, $profiles)(new ConsolidateDailyProfilesMessage());

        self::assertSame('Chaudière Frisquet.', $stored);
    }

    public function testSurvivesABusyMiddlewareWithoutFailingTheMessage(): void
    {
        $user = new DashboardUser('anthony');
        $conversation = (new ChatConversation())->setUser($user);
        (new \ReflectionProperty(ChatConversation::class, 'id'))->setValue($conversation, 12);
        $message = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent('Une Frisquet.');

        $messages = $this->createMock(ChatMessageRepository::class);
        $messages->method('findAssistantDoneBetween')->willReturn([$message]);

        $profiles = $this->createMock(ChatUserProfileRepository::class);
        $profiles->method('findProfile')->willReturn(null);
        $profiles->expects(self::never())->method('storeProfile');

        $busy = new MockResponse('{"error": "busy"}', ['http_code' => 409]);

        // Aucune exception ne doit remonter : le message n'est pas retenté.
        $this->handler([$busy], $messages, $profiles)(new ConsolidateDailyProfilesMessage());

        self::addToAssertionCount(1);
    }

    /** @param MockResponse[] $responses */
    private function handler(
        array $responses,
        ChatMessageRepository $messages,
        ChatUserProfileRepository $profiles,
    ): ConsolidateDailyProfilesHandler {
        $service = new ChatDailyProfileService(
            $messages,
            $profiles,
            new ChatMiddlewareClient(new MockHttpClient($responses), 'http://127.0.0.1:8090', 'token'),
            $this->createMock(EntityManagerInterface::class),
            new NullLogger(),
        );

        return new ConsolidateDailyProfilesHandler($service, new NullLogger());
    }
}
