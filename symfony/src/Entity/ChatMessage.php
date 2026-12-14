<?php

namespace App\Entity;

use App\Enum\ChatMessageLevel;
use App\Enum\ChatMessageRole;
use App\Enum\ChatMessageStatus;
use App\Repository\ChatMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ChatMessageRepository::class)]
class ChatMessage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ChatConversation::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ChatConversation $conversation;

    #[ORM\Column(type: 'string', enumType: ChatMessageRole::class)]
    private ChatMessageRole $role;

    #[ORM\Column(type: Types::TEXT)]
    private string $content;

    #[ORM\Column(length: 10)]
    private string $mode = 'local';

    /** Niveau de génération local, ignoré en mode pro. */
    #[ORM\Column(type: 'string', length: 10, enumType: ChatMessageLevel::class, options: ['default' => 'local'])]
    private ChatMessageLevel $level = ChatMessageLevel::Local;

    #[ORM\Column(type: 'string', enumType: ChatMessageStatus::class)]
    private ChatMessageStatus $status = ChatMessageStatus::Pending;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $error = null;

    /** Réservé S4 (mémoire) : résumé du message. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $summary = null;

    /** Réservé S4 (mémoire) : mots-clés extraits. */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $keywords = null;

    /**
     * Nombre de tentatives de résumé déjà échouées. Le sweep cesse de reprendre
     * le message au-delà de ChatMessageRepository::MAX_SUMMARY_ATTEMPTS : sans
     * ce plafond, un backend LLM durablement incapable de résumer (profil à
     * raisonnement, backend indisponible) faisait boucler le sweep sans fin.
     */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $summaryAttempts = 0;

    /** Mode recherche : sources web utilisées (id/titre/url), citations [n] dans le contenu. */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $sources = null;

    /**
     * Payloads réellement envoyés au middleware LLM pendant la génération de
     * ce message, dans l'ordre des appels : les clients (web et natifs)
     * affichent ce que le modèle a reçu. Null hors génération locale (mode pro,
     * message utilisateur) ou pour les messages antérieurs à ce champ.
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $middlewarePayload = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConversation(): ChatConversation
    {
        return $this->conversation;
    }

    public function setConversation(ChatConversation $conversation): static
    {
        $this->conversation = $conversation;

        return $this;
    }

    public function getRole(): ChatMessageRole
    {
        return $this->role;
    }

    public function setRole(ChatMessageRole $role): static
    {
        $this->role = $role;

        return $this;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $content): static
    {
        $this->content = $content;

        return $this;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function setMode(string $mode): static
    {
        $this->mode = $mode;

        return $this;
    }

    public function getLevel(): ChatMessageLevel
    {
        return $this->level;
    }

    public function setLevel(ChatMessageLevel $level): static
    {
        $this->level = $level;

        return $this;
    }

    public function getStatus(): ChatMessageStatus
    {
        return $this->status;
    }

    public function setStatus(ChatMessageStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): static
    {
        $this->error = $error;

        return $this;
    }

    public function getSummary(): ?string
    {
        return $this->summary;
    }

    public function setSummary(?string $summary): static
    {
        $this->summary = $summary;

        return $this;
    }

    public function getKeywords(): ?array
    {
        return $this->keywords;
    }

    public function setKeywords(?array $keywords): static
    {
        $this->keywords = $keywords;

        return $this;
    }

    public function getSummaryAttempts(): int
    {
        return $this->summaryAttempts;
    }

    public function setSummaryAttempts(int $summaryAttempts): static
    {
        $this->summaryAttempts = $summaryAttempts;

        return $this;
    }

    /** @return array<int, array{id: int, title: string, url: string}>|null */
    public function getSources(): ?array
    {
        return $this->sources;
    }

    /** @param array<int, array{id: int, title: string, url: string}>|null $sources */
    public function setSources(?array $sources): static
    {
        $this->sources = $sources;

        return $this;
    }

    /** @return list<array<string, mixed>>|null */
    public function getMiddlewarePayload(): ?array
    {
        return $this->middlewarePayload;
    }

    /** @param list<array<string, mixed>>|null $middlewarePayload */
    public function setMiddlewarePayload(?array $middlewarePayload): static
    {
        $this->middlewarePayload = $middlewarePayload;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function setStartedAt(?\DateTimeImmutable $startedAt): static
    {
        $this->startedAt = $startedAt;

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
}
