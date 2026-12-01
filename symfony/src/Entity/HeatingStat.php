<?php

namespace App\Entity;

use App\Repository\HeatingStatRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One sampled state of a climate entity (Schneider Wiser thermostats via Home
 * Assistant), recorded by HeatingService when the room state changes or at a
 * minimum sampling interval; backs the /heating history page.
 */
#[ORM\Entity(repositoryClass: HeatingStatRepository::class)]
#[ORM\Table(name: 'heating_stat')]
#[ORM\Index(name: 'idx_heating_stat_entity_ts', columns: ['entity_id', 'ts'])]
#[ORM\Index(name: 'idx_heating_stat_ts', columns: ['ts'])]
class HeatingStat
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 190)]
    private ?string $entityId = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $ts;

    #[ORM\Column(nullable: true)]
    private ?float $temperature = null;

    #[ORM\Column(nullable: true)]
    private ?float $setpoint = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $hvacMode = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $hvacAction = null;

    /**
     * Cumulative energy delivered by the room's Wiser actuators (kWh) at
     * sampling time; null when the room has no energy sensor.
     */
    #[ORM\Column(nullable: true)]
    private ?float $energyKwh = null;

    public function __construct(string $entityId, \DateTimeImmutable $ts)
    {
        $this->entityId = $entityId;
        $this->ts = $ts;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEntityId(): ?string
    {
        return $this->entityId;
    }

    public function getTs(): \DateTimeImmutable
    {
        return $this->ts;
    }

    public function getTemperature(): ?float
    {
        return $this->temperature;
    }

    public function setTemperature(?float $temperature): static
    {
        $this->temperature = $temperature;

        return $this;
    }

    public function getSetpoint(): ?float
    {
        return $this->setpoint;
    }

    public function setSetpoint(?float $setpoint): static
    {
        $this->setpoint = $setpoint;

        return $this;
    }

    public function getHvacMode(): ?string
    {
        return $this->hvacMode;
    }

    public function setHvacMode(?string $hvacMode): static
    {
        $this->hvacMode = $hvacMode;

        return $this;
    }

    public function getHvacAction(): ?string
    {
        return $this->hvacAction;
    }

    public function setHvacAction(?string $hvacAction): static
    {
        $this->hvacAction = $hvacAction;

        return $this;
    }

    public function getEnergyKwh(): ?float
    {
        return $this->energyKwh;
    }

    public function setEnergyKwh(?float $energyKwh): static
    {
        $this->energyKwh = $energyKwh;

        return $this;
    }

    public function isHeating(): bool
    {
        return $this->hvacAction === 'heating';
    }
}
