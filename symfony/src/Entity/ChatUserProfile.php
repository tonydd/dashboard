<?php

namespace App\Entity;

use App\Repository\ChatUserProfileRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ChatUserProfileRepository::class)]
class ChatUserProfile
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: DashboardUser::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private DashboardUser $user;

    /**
     * Profil résumé de l'utilisateur (faits durables + préférences),
     * consolidé par le LLM local à chaque summarize de message assistant.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $profile = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct(DashboardUser $user)
    {
        $this->user = $user;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): DashboardUser
    {
        return $this->user;
    }

    public function getProfile(): ?string
    {
        return $this->profile;
    }

    public function setProfile(?string $profile): static
    {
        $this->profile = $profile;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }
}
