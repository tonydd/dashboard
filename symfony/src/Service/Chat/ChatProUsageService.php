<?php

namespace App\Service\Chat;

use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

/**
 * Compteur d'usage cumulé du mode pro, suivi par nos soins dans KeyValue
 * (l'API Mistral ne renvoie que l'usage de chaque requête, pas un cumul).
 * État : {requests, inputTokens, outputTokens, updatedAt}.
 */
final readonly class ChatProUsageService
{
    public function __construct(
        private KeyValueRepository $keyValues,
    ) {
    }

    /**
     * @return array{requests: int, inputTokens: int, outputTokens: int, updatedAt: ?string}
     */
    public function get(): array
    {
        $stored = $this->keyValues->getValue(KeyValueKey::ChatProUsage);
        $updatedAt = $this->keyValues->getUpdatedAt(KeyValueKey::ChatProUsage);

        return [
            'requests' => (int) ($stored['requests'] ?? 0),
            'inputTokens' => (int) ($stored['inputTokens'] ?? 0),
            'outputTokens' => (int) ($stored['outputTokens'] ?? 0),
            'updatedAt' => $updatedAt?->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * Incrémente le compteur et retourne le nouvel état.
     *
     * @return array{requests: int, inputTokens: int, outputTokens: int, updatedAt: ?string}
     */
    public function record(int $inputTokens, int $outputTokens): array
    {
        $current = $this->get();
        $state = [
            'requests' => $current['requests'] + 1,
            'inputTokens' => $current['inputTokens'] + $inputTokens,
            'outputTokens' => $current['outputTokens'] + $outputTokens,
        ];
        $this->keyValues->setValue(KeyValueKey::ChatProUsage, $state);

        return $this->get();
    }
}
