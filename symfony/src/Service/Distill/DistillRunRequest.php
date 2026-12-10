<?php

namespace App\Service\Distill;

/**
 * Paramètres d'un run de distillation, tels que fournis par la ligne de
 * commande. Le mode simulation est actif par défaut : aucun appel externe tant
 * que l'exploitant ne l'a pas explicitement levé.
 */
final readonly class DistillRunRequest
{
    public function __construct(
        public ?string $targetDate = null,
        public bool $dryRun = true,
        public ?int $limit = null,
        public ?string $until = null,
        public bool $oldest = false,
    ) {
    }
}
