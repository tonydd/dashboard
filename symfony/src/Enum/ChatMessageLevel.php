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
    case Standard = 'standard';
    case Deep = 'deep';
    case Investigation = 'research';
    case Assistant = 'assistant';
}
