<?php

namespace App\Service\Distill;

/**
 * Un tour utilisateur terminé, candidat à la distillation : message user, sa
 * réponse assistant, et les métadonnées nécessaires au rejeu et à l'export.
 * Les identifiants restent internes : ils ne sortent jamais du poste, seules
 * leurs empreintes sont exportées.
 */
final readonly class TurnCandidate
{
    /**
     * @param array<int, array{id: int, title: string, url: string}> $storedSources sources web archivées par l'application pour cette réponse
     */
    public function __construct(
        public int $conversationId,
        public int $userMessageId,
        public ?int $assistantMessageId,
        public \DateTimeImmutable $userMessageAt,
        public ?\DateTimeImmutable $assistantMessageAt,
        public string $level,
        public string $mode,
        public string $assistantStatus,
        public string $userContent,
        public string $assistantContent,
        public array $storedSources,
        public int $turnIndex,
    ) {
    }

    /**
     * Motif d'inéligibilité, ou null si le tour est exploitable. Un tour dont
     * la réponse manque encore est « en attente » : il sera réexaminé lors
     * d'un prochain run, sans être ni traité ni perdu.
     */
    public function ineligibilityReason(): ?string
    {
        if (trim($this->userContent) === '') {
            return 'empty_user_message';
        }
        if ($this->assistantMessageId === null) {
            return 'awaiting_assistant';
        }
        if ($this->assistantStatus !== 'done') {
            return match ($this->assistantStatus) {
                'stopped' => 'assistant_stopped',
                'error' => 'assistant_error',
                'pending', 'running', 'waiting' => 'awaiting_assistant',
                default => 'assistant_not_completed',
            };
        }
        if (trim($this->assistantContent) === '') {
            return 'assistant_empty';
        }
        if (!in_array($this->level, ['local', 'standard', 'deep'], true)) {
            // « local » est le niveau fusionné (standard + deep) ; les niveaux
            // historiques standard et deep restent acceptés (tours anciens).
            // Les niveaux research et assistant ont leur propre pipeline
            // (investigation multi-tours, boucle d'outils) : hors périmètre.
            return 'unsupported_level';
        }

        return null;
    }

    public function isEligible(): bool
    {
        return $this->ineligibilityReason() === null;
    }
}
