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

    public function testFindUnsummarizedDoneOnlyReturnsOldEnoughDoneMessages(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatMessageRepository $repository */
        $repository = $em->getRepository(ChatMessage::class);

        $user = $this->createUser($em, 'mem-sweep-');
        $conv = (new ChatConversation())->setUser($user)->setTitle('conv');
        $em->persist($conv);

        // Le délai du sweep se mesure sur la FIN de la réponse de l'agent
        // (finishedAt) : 1 min après la première réponse, il y a quelque chose
        // à résumer.
        $old = $this->assistantDone($conv, 'vieux', null);
        $old->setFinishedAt(new \DateTimeImmutable('-30 minutes'));
        $recent = $this->assistantDone($conv, 'récent', null);
        $recent->setFinishedAt(new \DateTimeImmutable('-30 seconds'));
        $summarized = $this->assistantDone($conv, 'déjà résumé', ['x']);
        $summarized->setFinishedAt(new \DateTimeImmutable('-30 minutes'));
        // Abandonné par le sweep après le plafond de tentatives : plus réélu.
        $exhausted = $this->assistantDone($conv, 'abandonné', null);
        $exhausted->setFinishedAt(new \DateTimeImmutable('-30 minutes'));
        $exhausted->setSummaryAttempts(ChatMessageRepository::MAX_SUMMARY_ATTEMPTS);
        $em->persist($old);
        $em->persist($recent);
        $em->persist($summarized);
        $em->persist($exhausted);
        $em->flush();

        try {
            $results = $repository->findUnsummarizedDone(1, 20);
            $ids = array_map(static fn (ChatMessage $m) => $m->getId(), $results);
            self::assertContains($old->getId(), $ids, 'Réponse terminée depuis plus d’1 min : retenu.');
            self::assertNotContains($recent->getId(), $ids, 'Réponse terminée depuis 30 s (< 1 min) : exclue.');
            self::assertNotContains($summarized->getId(), $ids, 'Déjà résumé : exclu.');
            self::assertNotContains($exhausted->getId(), $ids, 'Plafond de tentatives atteint : le sweep ne le reprend plus.');
        } finally {
            foreach ([$old, $recent, $summarized, $exhausted] as $m) {
                $em->remove($m);
            }
            $em->remove($conv);
            $this->removeUser($em, $user);
            $em->flush();
        }
    }

    public function testFindStaleInProgressReturnsOnlyLongRunningGenerationStates(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatMessageRepository $repository */
        $repository = $em->getRepository(ChatMessage::class);

        $user = $this->createUser($em, 'chat-stale-');
        $conv = (new ChatConversation())->setUser($user)->setTitle('conv');
        $em->persist($conv);

        // Worker tué en pleine génération : plus rien ne clôturera ce message.
        $staleRunning = $this->assistantWithStatus($conv, ChatMessageStatus::Running);
        $staleRunning->setStartedAt(new \DateTimeImmutable('-60 minutes'));
        // Modèle indisponible puis worker redémarré : la relance est perdue.
        $staleWaiting = $this->assistantWithStatus($conv, ChatMessageStatus::Waiting);
        $staleWaiting->setStartedAt(new \DateTimeImmutable('-45 minutes'));
        // En cours normal, démarré il y a 2 min.
        $fresh = $this->assistantWithStatus($conv, ChatMessageStatus::Running);
        $fresh->setStartedAt(new \DateTimeImmutable('-2 minutes'));
        // Jamais pris par un worker, mais tout juste envoyé.
        $freshPending = $this->assistantWithStatus($conv, ChatMessageStatus::Pending);
        // Réponse terminée ancienne : hors périmètre (statut terminal).
        $oldDone = $this->assistantDone($conv, 'terminée', null);
        $oldDone->setFinishedAt(new \DateTimeImmutable('-60 minutes'));
        $em->persist($staleRunning);
        $em->persist($staleWaiting);
        $em->persist($fresh);
        $em->persist($freshPending);
        $em->persist($oldDone);
        $em->flush();

        try {
            $ids = array_map(
                static fn (ChatMessage $m): ?int => $m->getId(),
                $repository->findStaleInProgress(30),
            );
            self::assertContains($staleRunning->getId(), $ids, 'running depuis 60 min : clôturé par le sweep.');
            self::assertContains($staleWaiting->getId(), $ids, 'waiting depuis 45 min : relance perdue, clôturé.');
            self::assertNotContains($fresh->getId(), $ids, 'Génération en cours (< 30 min) : préservée.');
            self::assertNotContains($freshPending->getId(), $ids, 'Message tout juste envoyé : préservé.');
            self::assertNotContains($oldDone->getId(), $ids, 'Statut terminal : hors périmètre.');
        } finally {
            foreach ([$staleRunning, $staleWaiting, $fresh, $freshPending, $oldDone] as $m) {
                $em->remove($m);
            }
            $em->remove($conv);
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

    private function assistantWithStatus(ChatConversation $conversation, ChatMessageStatus $status): ChatMessage
    {
        return (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(ChatMessageRole::Assistant)
            ->setStatus($status)
            ->setContent('');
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
