<?php

namespace App\Tests\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Repository\ChatConversationRepository;
use App\Service\Chat\ChatConversationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ChatConversationServiceTest extends KernelTestCase
{
    public function testCreateForAppliesDefaultTitleAndCustomTitle(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $service = self::getContainer()->get(ChatConversationService::class);
        $user = $this->createUser($em, 'conv-title-');

        try {
            $default = $service->createFor($user, null);
            self::assertSame('Nouvelle conversation', $default->getTitle());
            self::assertFalse($default->isArchived());

            $custom = $service->createFor($user, '  Ma discussion  ');
            self::assertSame('Ma discussion', $custom->getTitle());
        } finally {
            $this->removeUser($em, $user);
        }
    }

    public function testExactlyTenActiveConversationsArchiveNothing(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatConversationService $service */
        $service = self::getContainer()->get(ChatConversationService::class);
        /** @var ChatConversationRepository $repository */
        $repository = $em->getRepository(ChatConversation::class);
        $user = $this->createUser($em, 'conv-ten-');

        try {
            for ($i = 0; $i < ChatConversationService::MAX_ACTIVE_CONVERSATIONS; $i++) {
                $service->createFor($user, "Conv {$i}");
            }
            self::assertSame(ChatConversationService::MAX_ACTIVE_CONVERSATIONS, $repository->countActiveByUser($user));
            self::assertCount(0, $repository->findArchivedByUser($user));
        } finally {
            $this->removeUser($em, $user);
        }
    }

    public function testEleventhConversationArchivesTheOldestActive(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatConversationService $service */
        $service = self::getContainer()->get(ChatConversationService::class);
        /** @var ChatConversationRepository $repository */
        $repository = $em->getRepository(ChatConversation::class);
        $user = $this->createUser($em, 'conv-eleven-');

        try {
            $first = $service->createFor($user, 'La plus ancienne');
            for ($i = 1; $i < ChatConversationService::MAX_ACTIVE_CONVERSATIONS; $i++) {
                $service->createFor($user, "Conv {$i}");
            }
            self::assertSame(ChatConversationService::MAX_ACTIVE_CONVERSATIONS, $repository->countActiveByUser($user), 'Exactement 10 actives : rien n\'est archivé.');

            $service->createFor($user, 'La onzième');
            $em->clear();

            self::assertSame(ChatConversationService::MAX_ACTIVE_CONVERSATIONS, $repository->countActiveByUser($user));
            $archived = $repository->findArchivedByUser($user);
            self::assertCount(1, $archived);
            self::assertSame($first->getId(), $archived[0]->getId(), 'La plus ancienne conversation active est archivée.');
        } finally {
            $this->removeUser($em, $user);
        }
    }

    public function testAutoArchiveIsScopedToUser(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatConversationService $service */
        $service = self::getContainer()->get(ChatConversationService::class);
        /** @var ChatConversationRepository $repository */
        $repository = $em->getRepository(ChatConversation::class);
        $userA = $this->createUser($em, 'conv-scope-a-');
        $userB = $this->createUser($em, 'conv-scope-b-');

        try {
            for ($i = 0; $i < ChatConversationService::MAX_ACTIVE_CONVERSATIONS + 1; $i++) {
                $service->createFor($userA, "A{$i}");
            }
            $service->createFor($userB, 'Conv B');

            self::assertCount(1, $repository->findArchivedByUser($userA), 'Seul l\'utilisateur A a une archive.');
            self::assertCount(0, $repository->findArchivedByUser($userB), 'Aucune fuite cross-user.');
            self::assertSame(1, $repository->countActiveByUser($userB));
        } finally {
            $this->removeUser($em, $userA);
            $this->removeUser($em, $userB);
        }
    }

    public function testConversationWithRunningAssistantIsNotArchived(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatConversationService $service */
        $service = self::getContainer()->get(ChatConversationService::class);
        /** @var ChatConversationRepository $repository */
        $repository = $em->getRepository(ChatConversation::class);
        $user = $this->createUser($em, 'conv-running-');

        try {
            $oldest = $service->createFor($user, 'En cours');
            $pending = (new ChatMessage())
                ->setConversation($oldest)
                ->setRole(ChatMessageRole::Assistant)
                ->setContent('')
                ->setStatus(ChatMessageStatus::Running);
            $em->persist($pending);
            $em->flush();

            for ($i = 1; $i < ChatConversationService::MAX_ACTIVE_CONVERSATIONS; $i++) {
                $service->createFor($user, "Conv {$i}");
            }
            $service->createFor($user, 'La onzième');

            $em->clear();
            self::assertFalse($repository->findOneByUser($oldest->getId(), $user)->isArchived(), 'Une conversation avec génération en cours n\'est jamais archivée.');
        } finally {
            $this->removeUser($em, $user);
        }
    }

    public function testSetArchivedTogglesTheFlag(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatConversationService $service */
        $service = self::getContainer()->get(ChatConversationService::class);
        $user = $this->createUser($em, 'conv-toggle-');

        try {
            $conversation = $service->createFor($user, 'À archiver');
            $service->setArchived($conversation, true);
            $em->clear();
            /** @var ChatConversationRepository $repository */
            $repository = $em->getRepository(ChatConversation::class);
            self::assertTrue($repository->findOneByUser($conversation->getId(), $user)->isArchived());

            $service->setArchived($repository->findOneByUser($conversation->getId(), $user), false);
            $em->clear();
            self::assertFalse($repository->findOneByUser($conversation->getId(), $user)->isArchived());
        } finally {
            $this->removeUser($em, $user);
        }
    }

    private function createUser(EntityManagerInterface $em, string $prefix): DashboardUser
    {
        $user = (new DashboardUser($prefix.bin2hex(random_bytes(6))))->setPassword('unused');
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function removeUser(EntityManagerInterface $em, DashboardUser $user): void
    {
        $em->clear();
        $stored = $em->getRepository(DashboardUser::class)->find($user->getId());
        if ($stored !== null) {
            $em->remove($stored);
            $em->flush();
        }
    }
}
