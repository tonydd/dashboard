<?php

namespace App\Entity;

use App\Repository\PushDeviceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PushDeviceRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_push_device_installation', columns: ['installation_id'])]
#[ORM\UniqueConstraint(name: 'uniq_push_device_endpoint', columns: ['endpoint_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_push_device_subscription_keys', columns: ['subscription_keys_hash'])]
class PushDevice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $installationId;

    #[ORM\Column(length: 64)]
    private string $credentialHash;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(type: Types::TEXT)]
    private string $endpoint;

    #[ORM\Column(length: 64)]
    private string $endpointHash;

    #[ORM\Column(length: 255)]
    private string $publicKey;

    #[ORM\Column(length: 255)]
    private string $authToken;

    #[ORM\Column(length: 64)]
    private string $subscriptionKeysHash;

    #[ORM\Column(length: 32)]
    private string $contentEncoding = 'aes128gcm';

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getInstallationId(): ?string
    {
        return $this->installationId;
    }

    public function setInstallationId(string $installationId): static
    {
        $this->installationId = $installationId;

        return $this;
    }

    public function getCredentialHash(): ?string
    {
        return $this->credentialHash;
    }

    public function setCredentialHash(string $credentialHash): static
    {
        $this->credentialHash = $credentialHash;

        return $this;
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

    public function getEndpoint(): ?string
    {
        return $this->endpoint;
    }

    public function setEndpoint(string $endpoint): static
    {
        $this->endpoint = $endpoint;
        $this->endpointHash = hash('sha256', $endpoint);

        return $this;
    }

    public function getEndpointHash(): ?string
    {
        return $this->endpointHash;
    }

    public function getPublicKey(): ?string
    {
        return $this->publicKey;
    }

    public function setPublicKey(string $publicKey): static
    {
        $this->publicKey = $publicKey;
        $this->updateSubscriptionKeysHash();

        return $this;
    }

    public function getAuthToken(): ?string
    {
        return $this->authToken;
    }

    public function setAuthToken(string $authToken): static
    {
        $this->authToken = $authToken;
        $this->updateSubscriptionKeysHash();

        return $this;
    }

    public function getSubscriptionKeysHash(): ?string
    {
        return $this->subscriptionKeysHash;
    }

    public function getContentEncoding(): ?string
    {
        return $this->contentEncoding;
    }

    public function setContentEncoding(string $contentEncoding): static
    {
        $this->contentEncoding = $contentEncoding;

        return $this;
    }

    public function isActive(): ?bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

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

    private function updateSubscriptionKeysHash(): void
    {
        if (isset($this->publicKey, $this->authToken)) {
            $this->subscriptionKeysHash = hash('sha256', json_encode([$this->publicKey, $this->authToken], JSON_THROW_ON_ERROR));
        }
    }
}
