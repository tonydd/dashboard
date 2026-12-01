<?php

namespace App\Entity;

use App\Repository\NotificationRuleRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: NotificationRuleRepository::class)]
#[ORM\Index(name: 'idx_notification_rule_enabled', columns: ['enabled'])]
class NotificationRule
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 120)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $message;

    #[ORM\Column]
    private bool $enabled = true;

    #[ORM\Column]
    private bool $targetAll = true;

    /** @var Collection<int, PushDevice> */
    #[ORM\ManyToMany(targetEntity: PushDevice::class)]
    #[ORM\JoinTable(name: 'notification_rule_target')]
    #[ORM\InverseJoinColumn(name: 'push_device_id', referencedColumnName: 'id', onDelete: 'RESTRICT')]
    private Collection $targets;

    #[ORM\Column(length: 64)]
    private string $source;

    #[ORM\Column(type: Types::JSON)]
    private array $condition;

    #[ORM\Column(nullable: true)]
    private ?int $repeatIntervalSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?bool $previousMatch = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $previousSubject = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastSentAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->targets = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function setMessage(string $message): static
    {
        $this->message = $message;

        return $this;
    }

    public function isEnabled(): ?bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): static
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function isTargetAll(): ?bool
    {
        return $this->targetAll;
    }

    public function setTargetAll(bool $targetAll): static
    {
        $this->targetAll = $targetAll;

        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(string $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function getCondition(): array
    {
        return $this->condition;
    }

    public function setCondition(array $condition): static
    {
        $this->condition = $condition;

        return $this;
    }

    public function getRepeatIntervalSeconds(): ?int
    {
        return $this->repeatIntervalSeconds;
    }

    public function setRepeatIntervalSeconds(?int $repeatIntervalSeconds): static
    {
        $this->repeatIntervalSeconds = $repeatIntervalSeconds;

        return $this;
    }

    public function isPreviousMatch(): ?bool
    {
        return $this->previousMatch;
    }

    public function setPreviousMatch(?bool $previousMatch): static
    {
        $this->previousMatch = $previousMatch;

        return $this;
    }

    public function getPreviousSubject(): ?string
    {
        return $this->previousSubject;
    }

    public function setPreviousSubject(?string $previousSubject): static
    {
        $this->previousSubject = $previousSubject;

        return $this;
    }

    public function getLastSentAt(): ?\DateTimeImmutable
    {
        return $this->lastSentAt;
    }

    public function setLastSentAt(?\DateTimeImmutable $lastSentAt): static
    {
        $this->lastSentAt = $lastSentAt;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    /**
     * @return Collection<int, PushDevice>
     */
    public function getTargets(): Collection
    {
        return $this->targets;
    }

    public function addTarget(PushDevice $target): static
    {
        if (!$this->targets->contains($target)) {
            $this->targets->add($target);
        }

        return $this;
    }

    public function removeTarget(PushDevice $target): static
    {
        $this->targets->removeElement($target);

        return $this;
    }
}
