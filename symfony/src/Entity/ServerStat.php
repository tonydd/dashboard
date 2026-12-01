<?php

namespace App\Entity;

use App\Repository\ServerStatRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ServerStatRepository::class)]
#[ORM\Table(name: 'server_stat')]
#[ORM\Index(name: 'idx_server_stat_recorded_at', columns: ['recorded_at'])]
class ServerStat
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $recordedAt;

    #[ORM\Column(nullable: true)]
    private ?float $cpuTempCelsius = null;

    #[ORM\Column(nullable: true)]
    private ?float $cpuLoad1m = null;

    #[ORM\Column(nullable: true)]
    private ?int $memoryUsedPercent = null;

    #[ORM\Column(nullable: true)]
    private ?int $swapUsedPercent = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?string $dockerSwapBytes = null;

    // New fields
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?string $networkRxBytes = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?string $networkTxBytes = null;

    #[ORM\Column(nullable: true)]
    private ?float $gpuTempCelsius = null;

    #[ORM\Column(nullable: true)]
    private ?float $gpuLoadPercent = null;

    #[ORM\Column(nullable: true)]
    private ?int $phpProcessCount = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?string $opcacheUsedBytes = null;

    #[ORM\Column(nullable: true)]
    private ?float $opcacheHitRate = null;

    public function __construct(\DateTimeImmutable $recordedAt)
    {
        $this->recordedAt = $recordedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRecordedAt(): \DateTimeImmutable
    {
        return $this->recordedAt;
    }

    public function getCpuTempCelsius(): ?float
    {
        return $this->cpuTempCelsius;
    }

    public function setCpuTempCelsius(?float $cpuTempCelsius): static
    {
        $this->cpuTempCelsius = $cpuTempCelsius;

        return $this;
    }

    public function getCpuLoad1m(): ?float
    {
        return $this->cpuLoad1m;
    }

    public function setCpuLoad1m(?float $cpuLoad1m): static
    {
        $this->cpuLoad1m = $cpuLoad1m;

        return $this;
    }

    public function getMemoryUsedPercent(): ?int
    {
        return $this->memoryUsedPercent;
    }

    public function setMemoryUsedPercent(?int $memoryUsedPercent): static
    {
        $this->memoryUsedPercent = $memoryUsedPercent;

        return $this;
    }

    public function getSwapUsedPercent(): ?int
    {
        return $this->swapUsedPercent;
    }

    public function setSwapUsedPercent(?int $swapUsedPercent): static
    {
        $this->swapUsedPercent = $swapUsedPercent;

        return $this;
    }

    public function getDockerSwapBytes(): ?int
    {
        return $this->dockerSwapBytes === null ? null : (int) $this->dockerSwapBytes;
    }

    public function setDockerSwapBytes(?int $dockerSwapBytes): static
    {
        $this->dockerSwapBytes = $dockerSwapBytes === null ? null : (string) $dockerSwapBytes;

        return $this;
    }

    public function getNetworkRxBytes(): ?int
    {
        return $this->networkRxBytes === null ? null : (int) $this->networkRxBytes;
    }

    public function setNetworkRxBytes(?int $networkRxBytes): static
    {
        $this->networkRxBytes = $networkRxBytes === null ? null : (string) $networkRxBytes;
        return $this;
    }

    public function getNetworkTxBytes(): ?int
    {
        return $this->networkTxBytes === null ? null : (int) $this->networkTxBytes;
    }

    public function setNetworkTxBytes(?int $networkTxBytes): static
    {
        $this->networkTxBytes = $networkTxBytes === null ? null : (string) $networkTxBytes;
        return $this;
    }

    public function getGpuTempCelsius(): ?float
    {
        return $this->gpuTempCelsius;
    }

    public function setGpuTempCelsius(?float $gpuTempCelsius): static
    {
        $this->gpuTempCelsius = $gpuTempCelsius;
        return $this;
    }

    public function getGpuLoadPercent(): ?float
    {
        return $this->gpuLoadPercent;
    }

    public function setGpuLoadPercent(?float $gpuLoadPercent): static
    {
        $this->gpuLoadPercent = $gpuLoadPercent;
        return $this;
    }

    public function getPhpProcessCount(): ?int
    {
        return $this->phpProcessCount;
    }

    public function setPhpProcessCount(?int $phpProcessCount): static
    {
        $this->phpProcessCount = $phpProcessCount;
        return $this;
    }

    public function getOpcacheUsedBytes(): ?int
    {
        return $this->opcacheUsedBytes === null ? null : (int) $this->opcacheUsedBytes;
    }

    public function setOpcacheUsedBytes(?int $opcacheUsedBytes): static
    {
        $this->opcacheUsedBytes = $opcacheUsedBytes === null ? null : (string) $opcacheUsedBytes;
        return $this;
    }

    public function getOpcacheHitRate(): ?float
    {
        return $this->opcacheHitRate;
    }

    public function setOpcacheHitRate(?float $opcacheHitRate): static
    {
        $this->opcacheHitRate = $opcacheHitRate;
        return $this;
    }
}
