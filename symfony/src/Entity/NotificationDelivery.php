<?php

namespace App\Entity;

use App\Repository\NotificationDeliveryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: NotificationDeliveryRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_notification_delivery_target', columns: ['occurrence_id', 'device_id'])]
#[ORM\Index(name: 'idx_notification_delivery_pending', columns: ['status', 'available_at'])]
#[ORM\Index(name: 'idx_notification_delivery_claim', columns: ['status', 'claimed_until'])]
class NotificationDelivery
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: NotificationOccurrence::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private NotificationOccurrence $occurrence;

    #[ORM\ManyToOne(targetEntity: PushDevice::class)]
    #[ORM\JoinColumn(nullable: false)]
    private PushDevice $device;

    #[ORM\Column(length: 32)]
    private string $status = 'pending';

    #[ORM\Column]
    private int $attempts = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $availableAt;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $claimToken = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $claimedUntil = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $errorCode = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getAttempts(): ?int
    {
        return $this->attempts;
    }

    public function setAttempts(int $attempts): static
    {
        $this->attempts = $attempts;

        return $this;
    }

    public function getAvailableAt(): ?\DateTimeImmutable
    {
        return $this->availableAt;
    }

    public function setAvailableAt(\DateTimeImmutable $availableAt): static
    {
        $this->availableAt = $availableAt;

        return $this;
    }

    public function getClaimToken(): ?string
    {
        return $this->claimToken;
    }

    public function setClaimToken(?string $claimToken): static
    {
        $this->claimToken = $claimToken;

        return $this;
    }

    public function getClaimedUntil(): ?\DateTimeImmutable
    {
        return $this->claimedUntil;
    }

    public function setClaimedUntil(?\DateTimeImmutable $claimedUntil): static
    {
        $this->claimedUntil = $claimedUntil;

        return $this;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function setFinishedAt(?\DateTimeImmutable $finishedAt): static
    {
        $this->finishedAt = $finishedAt;

        return $this;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function setErrorCode(?string $errorCode): static
    {
        $this->errorCode = $errorCode;

        return $this;
    }

    public function getOccurrence(): ?NotificationOccurrence
    {
        return $this->occurrence;
    }

    public function setOccurrence(?NotificationOccurrence $occurrence): static
    {
        $this->occurrence = $occurrence;

        return $this;
    }

    public function getDevice(): ?PushDevice
    {
        return $this->device;
    }

    public function setDevice(?PushDevice $device): static
    {
        $this->device = $device;

        return $this;
    }
}
