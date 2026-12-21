<?php

namespace App\Entity;

use App\Enum\KeyValueKey;
use App\Repository\WaterHeaterStatRepository;
use App\Service\WaterHeaterLevel;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: WaterHeaterStatRepository::class)]
class WaterHeaterStat
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private ?\DateTimeInterface $ts = null;

    #[ORM\Column]
    private ?int $wh = null;

    #[ORM\Column]
    private ?int $available40Degrees = null;

    #[ORM\Column]
    private bool $heatingState = false;

    #[ORM\Column]
    private ?float $waterTemperature = null;

    #[ORM\Column(nullable: true)]
    private ?float $targetTemperature = null;

    #[ORM\Column(nullable: true)]
    private ?float $bottomTemperature = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    private ?bool $absenceMode = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTs(): ?\DateTimeInterface
    {
        return $this->ts;
    }

    public function setTs(\DateTimeInterface $ts): static
    {
        $this->ts = $ts;

        return $this;
    }

    public function getWh(): ?int
    {
        return $this->wh;
    }

    public function setWh(int $wh): static
    {
        $this->wh = $wh;

        return $this;
    }

    public function getAvailable40Degrees(): ?int
    {
        return $this->available40Degrees;
    }

    public function setAvailable40Degrees(int $available40Degrees): static
    {
        $this->available40Degrees = $available40Degrees;

        return $this;
    }

    public function isHeatingState(): bool
    {
        return $this->heatingState;
    }

    public function setHeatingState(bool $heatingState): WaterHeaterStat
    {
        $this->heatingState = $heatingState;
        return $this;
    }

    public function getWaterTemperature(): ?float
    {
        return $this->waterTemperature;
    }

    public function setWaterTemperature(?float $waterTemperature): WaterHeaterStat
    {
        $this->waterTemperature = $waterTemperature;
        return $this;
    }

    public function getTargetTemperature(): ?float
    {
        return $this->targetTemperature;
    }

    public function setTargetTemperature(?float $targetTemperature): static
    {
        $this->targetTemperature = $targetTemperature;

        return $this;
    }

    public function getBottomTemperature(): ?float
    {
        return $this->bottomTemperature;
    }

    public function setBottomTemperature(?float $bottomTemperature): static
    {
        $this->bottomTemperature = $bottomTemperature;

        return $this;
    }

    public function getHeatPercent(): ?int
    {
        return WaterHeaterLevel::heatPercent($this->waterTemperature, $this->targetTemperature);
    }

    public function isAbsenceMode(): bool
    {
        return (bool) $this->absenceMode;
    }

    public function setAbsenceMode(bool $absenceMode): WaterHeaterStat
    {
        $this->absenceMode = $absenceMode;
        return $this;
    }

    public static function currentValueKey(): KeyValueKey
    {
        return KeyValueKey::Thermor;
    }
}
