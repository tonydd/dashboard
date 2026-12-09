<?php

namespace App\Entity;

use App\Repository\CameraEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One motion incident reported by a camera node.
 *
 * The snapshot and the clips live outside the database (see
 * `App\Service\CameraMediaStorage`): MySQL keeps the metadata and the relative
 * paths, which keeps the table small and lets the media volume rotate on its own.
 *
 * `clipPath` is the MP4 uploaded by the node, kept only while the WebM rendition
 * is being produced; `webmPath` is the compressed copy that stays. The original
 * file survives on the device, so the server drops the MP4 once it is converted.
 */
#[ORM\Entity(repositoryClass: CameraEventRepository::class)]
#[ORM\Index(name: 'idx_camera_event_detected', columns: ['detected_at'])]
#[ORM\Index(name: 'idx_camera_event_camera_detected', columns: ['camera', 'detected_at'])]
class CameraEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 60)]
    private string $camera;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $detectedAt;

    #[ORM\Column(type: Types::FLOAT)]
    private float $confidence;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $snapshotPath = null;

    #[ORM\Column(nullable: true)]
    private ?int $snapshotBytes = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $clipPath = null;

    #[ORM\Column(nullable: true)]
    private ?int $clipDurationMs = null;

    #[ORM\Column(nullable: true)]
    private ?int $clipBytes = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $webmPath = null;

    #[ORM\Column(nullable: true)]
    private ?int $webmBytes = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $camera,
        \DateTimeImmutable $detectedAt,
        float $confidence,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        $this->camera = $camera;
        $this->detectedAt = $detectedAt;
        $this->confidence = $confidence;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCamera(): string
    {
        return $this->camera;
    }

    public function getDetectedAt(): \DateTimeImmutable
    {
        return $this->detectedAt;
    }

    public function getConfidence(): float
    {
        return $this->confidence;
    }

    public function getSnapshotPath(): ?string
    {
        return $this->snapshotPath;
    }

    public function setSnapshotPath(?string $snapshotPath): static
    {
        $this->snapshotPath = $snapshotPath;

        return $this;
    }

    public function getSnapshotBytes(): ?int
    {
        return $this->snapshotBytes;
    }

    public function setSnapshotBytes(?int $bytes): static
    {
        $this->snapshotBytes = $bytes;

        return $this;
    }

    public function getClipPath(): ?string
    {
        return $this->clipPath;
    }

    public function setClipPath(?string $clipPath): static
    {
        $this->clipPath = $clipPath;

        return $this;
    }

    public function getClipDurationMs(): ?int
    {
        return $this->clipDurationMs;
    }

    public function setClipDurationMs(?int $clipDurationMs): static
    {
        $this->clipDurationMs = $clipDurationMs;

        return $this;
    }

    public function getClipBytes(): ?int
    {
        return $this->clipBytes;
    }

    public function setClipBytes(?int $clipBytes): static
    {
        $this->clipBytes = $clipBytes;

        return $this;
    }

    public function getWebmPath(): ?string
    {
        return $this->webmPath;
    }

    public function setWebmPath(?string $webmPath): static
    {
        $this->webmPath = $webmPath;

        return $this;
    }

    public function getWebmBytes(): ?int
    {
        return $this->webmBytes;
    }

    public function setWebmBytes(?int $webmBytes): static
    {
        $this->webmBytes = $webmBytes;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
