<?php

namespace App\Tests\Repository;

use App\Entity\ChatUserProfile;
use App\Entity\DashboardUser;
use App\Repository\ChatUserProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ChatUserProfileRepositoryTest extends KernelTestCase
{
    public function testStoreProfileCreatesThenUpdatesWithoutDuplicates(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ChatUserProfileRepository $repository */
        $repository = $em->getRepository(ChatUserProfile::class);

        $user = $this->createUser($em);
        try {
            // Régression : le premier storeProfile (persistance d'une nouvelle
            // entité) levait « Call to a member function persist() on null »
            // car $_em est privé depuis Doctrine ORM 3.
            $created = $repository->storeProfile($user, 'profil initial');
            $em->flush();

            self::assertNotNull($created->getId(), 'Le nouveau profil est persisté (chemin création, anciennement cassé).');

            $updated = $repository->storeProfile($user, 'profil consolidé');
            $em->flush();

            self::assertSame($created->getId(), $updated->getId(), 'Le second appel met à jour, ne duplique pas.');
            self::assertCount(1, $repository->findBy(['user' => $user]), 'Un seul profil par utilisateur.');
            self::assertSame('profil consolidé', $repository->findProfile($user)?->getProfile());
        } finally {
            $stored = $repository->findProfile($user);
            if ($stored instanceof ChatUserProfile) {
                $em->remove($stored);
            }
            $storedUser = $em->getRepository(DashboardUser::class)->find($user->getId());
            if ($storedUser instanceof DashboardUser) {
                $em->remove($storedUser);
            }
            $em->flush();
        }
    }

    private function createUser(EntityManagerInterface $em): DashboardUser
    {
        $user = (new DashboardUser('profile-repo-'.bin2hex(random_bytes(6))))->setPassword('unused');
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
