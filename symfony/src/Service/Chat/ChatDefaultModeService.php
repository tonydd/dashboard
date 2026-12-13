<?php

namespace App\Service\Chat;

use App\Entity\DashboardUser;
use App\Enum\KeyValueKey;
use App\Repository\KeyValueRepository;

/**
 * Mode Minichat par défaut, réglé par utilisateur dans l'admin « Chat IA »
 * (KeyValue {userId: sélection}, comme ChatProUsage : pas de table dédiée).
 *
 * La sélection reprend exactement les valeurs des radios du sélecteur du
 * Minichat (« local » fusionné, « local:assistant » Assistant, « pro »).
 * Aucune valeur pour un utilisateur = défaut du code (Local), et le dernier
 * mode choisi dans le navigateur (localStorage) reprend la main.
 */
final readonly class ChatDefaultModeService
{
    /** Valeur sélectionnée quand aucun défaut n'est configuré. */
    public const DEFAULT_SELECTION = 'local';

    /** Sélections acceptées : mêmes valeurs que le sélecteur de mode du chat. */
    public const SELECTIONS = ['local', 'local:assistant', 'pro'];

    /**
     * Sélections historiques, encore lues en base (KeyValue
     * chat_default_modes) et normalisées vers « local ».
     */
    public const LEGACY_TO_SELECTION = [
        'local:standard' => 'local',
        'local:deep' => 'local',
        'local:research' => 'local',
    ];

    /** Libellés affichés (admin « Chat IA » et commande `app:chat:mode`). */
    public const LABELS = [
        'local' => 'Local (privé, plus lent)',
        'local:assistant' => 'Assistant',
        'pro' => 'Pro (Mistral, payant)',
    ];

    public function __construct(
        private KeyValueRepository $keyValues,
    ) {
    }

    /**
     * Sélection appliquée à l'ouverture du Minichat pour cet utilisateur :
     * le défaut configuré, sinon le défaut du code.
     */
    public function selectionFor(?DashboardUser $user): string
    {
        return $this->configuredFor($user) ?? self::DEFAULT_SELECTION;
    }

    /**
     * Défaut configuré pour l'utilisateur, ou null s'il n'en a pas (le chat
     * retombe alors sur le dernier mode mémorisé par le navigateur).
     */
    public function configuredFor(?DashboardUser $user): ?string
    {
        $userId = $user?->getId();
        if ($userId === null) {
            return null;
        }

        return $this->all()[$userId] ?? null;
    }

    /** Libellé lisible d'une sélection (« local:assistant » → « Assistant »). */
    public static function label(string $selection): string
    {
        return self::LABELS[$selection] ?? $selection;
    }

    /**
     * Défauts configurés, indexés par identifiant d'utilisateur.
     *
     * @return array<int, string>
     */
    public function all(): array
    {
        $stored = $this->keyValues->getValue(KeyValueKey::ChatDefaultModes);
        if (!is_array($stored)) {
            return [];
        }

        $modes = [];
        foreach ($stored as $userId => $selection) {
            if (!is_string($selection)) {
                continue;
            }
            // Normalisation des valeurs historiques (ex. « local:deep ») vers
            // la sélection fusionnée « local ».
            $selection = self::LEGACY_TO_SELECTION[$selection] ?? $selection;
            if (in_array($selection, self::SELECTIONS, true)) {
                $modes[(int) $userId] = $selection;
            }
        }

        return $modes;
    }

    /**
     * Enregistre (ou supprime, avec une sélection vide) le défaut de
     * l'utilisateur. Effet au prochain chargement du Minichat : rien à
     * propager aux workers.
     */
    public function save(DashboardUser $user, ?string $selection): void
    {
        $userId = $user->getId();
        if ($userId === null) {
            return;
        }

        $modes = $this->all();
        if ($selection === null || $selection === '') {
            unset($modes[$userId]);
        } else {
            $modes[$userId] = self::LEGACY_TO_SELECTION[$selection] ?? $selection;
        }

        $this->keyValues->setValue(KeyValueKey::ChatDefaultModes, $modes === [] ? null : $modes);
    }
}
