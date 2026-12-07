<?php

namespace App\Repository;

use App\Entity\ChatUserProfile;
use App\Entity\DashboardUser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ChatUserProfile> */
class ChatUserProfileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChatUserProfile::class);
    }

    /** Profil résumé courant de l'utilisateur, ou null si aucun encore extrait. */
    public function findProfile(DashboardUser $user): ?ChatUserProfile
    {
        return $this->findOneBy(['user' => $user]);
    }

    /**
     * Crée ou met à jour le profil résumé de l'utilisateur. Persiste l'entité
     * mais ne flushe PAS : l'appelant (ChatMemoryService::summarize) flushe
     * avec le reste au même moment, pour que summary/keywords et profil
     * restent cohérents (échec = rien d'écrit, le sweep retentera).
     */
    public function storeProfile(DashboardUser $user, string $content): ChatUserProfile
    {
        $profile = $this->findProfile($user);
        if (!$profile instanceof ChatUserProfile) {
            $profile = new ChatUserProfile($user);
            // $_em est privé depuis Doctrine ORM 3 : passer par getEntityManager().
            $this->getEntityManager()->persist($profile);
        }
        $profile->setProfile($content);
        $profile->setUpdatedAt(new \DateTimeImmutable());

        return $profile;
    }
}
