<?php

namespace App\Service\Distill;

/**
 * État persistant d'une journée de distillation : un enregistrement par tour
 * (indexé par l'empreinte du tour) et les compteurs du dernier run.
 *
 * L'état ne contient que des données déjà anonymisées et des empreintes : ni
 * identifiant de conversation en clair, ni texte antérieur au caviardage.
 */
final class DayState
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_TEACHER_SUCCEEDED = 'teacher_succeeded';
    public const STATUS_LOCAL_SUCCEEDED = 'local_succeeded';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_FAILED = 'failed';
    public const STATUS_DRY_RUN = 'dry_run';

    /**
     * @param array<string, array<string, mixed>> $turns
     * @param array<string, mixed>                $run
     */
    public function __construct(
        public readonly string $targetDate,
        public array $turns = [],
        public array $run = [],
    ) {
    }

    /** @return array<string, mixed>|null */
    public function turn(string $turnHash): ?array
    {
        return $this->turns[$turnHash] ?? null;
    }

    /** @param array<string, mixed> $entry */
    public function putTurn(string $turnHash, array $entry): void
    {
        $this->turns[$turnHash] = $entry;
    }

    /**
     * Tours prêts à être exportés : réponse enseignante et rejeu local
     * disponibles, statut terminal heureux.
     *
     * @return array<string, array<string, mixed>>
     */
    public function exportableTurns(): array
    {
        return array_filter(
            $this->turns,
            static fn (array $turn): bool => in_array($turn['status'] ?? null, [self::STATUS_COMPLETED, self::STATUS_LOCAL_SUCCEEDED], true)
                && isset($turn['teacher']['content'], $turn['local']['content']),
        );
    }

    /**
     * Tâches synthétiques du mode « fill » prêtes à l'export : appel
     * enseignant disponible, AUCUN rejeu local (règle du mode fill).
     *
     * @return array<string, array<string, mixed>>
     */
    public function exportableSyntheticTurns(): array
    {
        return array_filter(
            $this->turns,
            static fn (array $turn): bool => ($turn['origin'] ?? null) === 'synthetic'
                && ($turn['status'] ?? null) === self::STATUS_COMPLETED
                && isset($turn['teacher']['content']),
        );
    }

    /** @return array<string, int> */
    public function countByStatus(): array
    {
        $counts = [];
        foreach ($this->turns as $turn) {
            $status = (string) ($turn['status'] ?? 'unknown');
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }

        return $counts;
    }

    public function hasPendingWork(): bool
    {
        foreach ($this->turns as $turn) {
            if (in_array($turn['status'] ?? null, [self::STATUS_PENDING, self::STATUS_TEACHER_SUCCEEDED], true)) {
                return true;
            }
        }

        return false;
    }
}
