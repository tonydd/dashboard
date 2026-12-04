<?php

namespace App\Tests\Repository;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Entity\DashboardUser;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Repository\ChatMessageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ChatMessageRepositoryTest extends KernelTestCase
{
    public function testSearchKeywordsIsScopedByUser(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatMessageRepository $repository */
        $repository = $em->getRepository(ChatMessage::class);

        $userA = $this->createUser($em, 'mem-scope-a-');
        $userB = $this->createUser($em, 'mem-scope-b-');

        $convA = (new ChatConversation())->setUser($userA)->setTitle('conv A');
        $convB = (new ChatConversation())->setUser($userB)->setTitle('conv B');
        $em->persist($convA);
        $em->persist($convB);

        $messageA = $this->assistantDone($convA, 'Chaudière réglée.', ['chaudière', 'chauffage']);
        $messageB = $this->assistantDone($convB, 'Chaudière aussi.', ['chaudière']);
        $em->persist($messageA);
        $em->persist($messageB);
        $em->flush();

        try {
            $resultsA = $repository->searchKeywords($userA, ['chaudière']);
            self::assertCount(1, $resultsA);
            self::assertSame($messageA->getId(), $resultsA[0]->getId(), 'Seul le message de l\'utilisateur A est retourné.');

            $resultsB = $repository->searchKeywords($userB, ['chaudière']);
            self::assertCount(1, $resultsB);
            self::assertSame($messageB->getId(), $resultsB[0]->getId(), 'Aucune fuite cross-user.');

            self::assertSame([], $repository->searchKeywords($userA, []), 'Liste de mots vide = aucun résultat.');
            self::assertSame([], $repository->searchKeywords($userA, ['inexistant']), 'Aucun match = liste vide.');
        } finally {
            $em->remove($messageA);
            $em->remove($messageB);
            $em->remove($convA);
            $em->remove($convB);
            $this->removeUser($em, $userA);
            $this->removeUser($em, $userB);
            $em->flush();
        }
    }

    public function testSearchKeywordsIgnoresNonDoneOrNonAssistantMessages(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatMessageRepository $repository */
        $repository = $em->getRepository(ChatMessage::class);

        $user = $this->createUser($em, 'mem-status-');
        $conv = (new ChatConversation())->setUser($user)->setTitle('conv');
        $em->persist($conv);

        $running = (new ChatMessage())->setConversation($conv)->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Running)->setContent('x')->setKeywords(['chaudière']);
        $userMsg = (new ChatMessage())->setConversation($conv)->setRole(ChatMessageRole::User)
            ->setStatus(ChatMessageStatus::Done)->setContent('x')->setKeywords(['chaudière']);
        $em->persist($running);
        $em->persist($userMsg);
        $em->flush();

        try {
            self::assertSame([], $repository->searchKeywords($user, ['chaudière']));
        } finally {
            $em->remove($running);
            $em->remove($userMsg);
            $em->remove($conv);
            $this->removeUser($em, $user);
            $em->flush();
        }
    }

    public function testFindUnsummarizedDoneOnlyReturnsMessagesOfOldEnoughConversations(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatMessageRepository $repository */
        $repository = $em->getRepository(ChatMessage::class);

        $user = $this->createUser($em, 'mem-sweep-');
        $oldConv = (new ChatConversation())->setUser($user)->setTitle('vieille conv');
        $oldConv->setCreatedAt(new \DateTimeImmutable('-30 minutes'));
        $recentConv = (new ChatConversation())->setUser($user)->setTitle('conv récente');
        $em->persist($oldConv);
        $em->persist($recentConv);

        // Le délai du sweep se mesure sur la CRÉATION de la conversation, pas sur
        // la fin du message : un message qui vient de finir est retenu si la
        // conversation a plus d'1 minute.
        $old = $this->assistantDone($oldConv, 'vieux', null);
        $old->setFinishedAt(new \DateTimeImmutable('-1 minute'));
        $recent = $this->assistantDone($recentConv, 'récent', null);
        $recent->setFinishedAt(new \DateTimeImmutable('-1 minute'));
        $summarized = $this->assistantDone($oldConv, 'déjà résumé', ['x']);
        $summarized->setFinishedAt(new \DateTimeImmutable('-1 minute'));
        $em->persist($old);
        $em->persist($recent);
        $em->persist($summarized);
        $em->flush();

        try {
            $results = $repository->findUnsummarizedDone(1, 20);
            $ids = array_map(static fn (ChatMessage $m) => $m->getId(), $results);
            self::assertContains($old->getId(), $ids, 'Conversation créée il y a plus d’1 min : retenu.');
            self::assertNotContains($recent->getId(), $ids, 'Conversation créée à l’instant (< 1 min) : exclue.');
            self::assertNotContains($summarized->getId(), $ids, 'Déjà résumé : exclu.');
        } finally {
            foreach ([$old, $recent, $summarized] as $m) {
                $em->remove($m);
            }
            $em->remove($oldConv);
            $em->remove($recentConv);
            $this->removeUser($em, $user);
            $em->flush();
        }
    }


    public function testClearSummariesForConversationInvalidatesOldSummariesForReindexing(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatMessageRepository $repository */
        $repository = $em->getRepository(ChatMessage::class);

        $user = $this->createUser($em, 'mem-reindex-');
        $conv = (new ChatConversation())->setUser($user)->setTitle('conv');
        $em->persist($conv);

        $summarized = $this->assistantDone($conv, 'ancien résumé', ['chaudière']);
        $summarized->setFinishedAt(new \DateTimeImmutable('-3 hours'));
        $fresh = $this->assistantDone($conv, 'sans résumé', null);
        $em->persist($summarized);
        $em->persist($fresh);
        $em->flush();
        $summarizedId = $summarized->getId();

        try {
            $count = $repository->clearSummariesForConversation($conv);
            self::assertSame(1, $count, 'Seul le message déjà résumé est invalidé.');
            $em->clear();
            $reloaded = $repository->find($summarizedId);
            self::assertNull($reloaded->getSummary());
            self::assertNull($reloaded->getKeywords());
            self::assertGreaterThan(new \DateTimeImmutable('-5 minutes'), $reloaded->getFinishedAt(), 'finishedAt remis à maintenant : le délai d\'1h du sweep repart de zéro.');
        } finally {
            $em->clear();
            foreach ([$summarized, $fresh] as $m) {
                $stored = $repository->find($m->getId());
                if ($stored instanceof ChatMessage) {
                    $em->remove($stored);
                }
            }
            $em->remove($em->find(ChatConversation::class, $conv->getId()));
            $this->removeUser($em, $user);
            $em->flush();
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
        $stored = $em->getRepository(DashboardUser::class)->find($user->getId());
        if ($stored instanceof DashboardUser) {
            $em->remove($stored);
        }
    }

    private function assistantDone(ChatConversation $conversation, string $content, ?array $keywords): ChatMessage
    {
        return (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus(ChatMessageStatus::Done)
            ->setContent($content)
            ->setSummary($keywords !== null ? 'résumé' : null)
            ->setKeywords($keywords)
            ->setFinishedAt(new \DateTimeImmutable());
    }
}
