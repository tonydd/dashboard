<?php

namespace App\Enum;

/**
 * Niveau de génération demandé au LLM local (transmis au middleware via le
 * champ « level », qui applique les paramètres du profil correspondant —
 * éditable dans l'admin « Chat IA »). Sans effet en mode pro.
 *
 * NB : le profil « fast » reste utilisé en interne (planification des requêtes,
 * résumés mémoire) via ChatMiddlewareClient::PROFILE_INTERNAL, mais n'est plus
 * proposé comme niveau de message.
 */
enum ChatMessageLevel: string
{
    /** Niveau fusionné unique du mode local (fusion standard + deep + research). */
    case Local = 'local';

    /**
     * Valeurs historiques (lecture seule) : encore présentes dans les lignes
     * anciennes de chat_message.level, et encore acceptées en entrée des vieux
     * clients (normalisées via self::normalize()). Ne plus utiliser pour de
     * nouveaux messages.
     */
    case Standard = 'standard';
    case Deep = 'deep';
    case Investigation = 'research';

    case Assistant = 'assistant';

    /** Niveaux proposés à la sélection (sélecteur UI / admin). */
    public const SELECTABLE = [self::Local, self::Assistant];

    /**
     * Normalise une valeur de niveau entrée par un client : les alias
     * historiques standard|deep|research sont fusionnés en self::Local.
     * Retourne null pour une valeur inconnue.
     */
    public static function normalize(string $value): ?self
    {
        return match ($value) {
            'local', 'standard', 'deep', 'research' => self::Local,
            'assistant' => self::Assistant,
            default => null,
        };
    }
}
