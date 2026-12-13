<?php

namespace App\Enum;

/**
 * Portée des sections personnelles d'un prompt du chat (profil durable et
 * mémoire indexée) : elles ne servent pas à la même chose à toutes les étapes
 * d'un pipeline, et un appel qui n'en a pas besoin ne doit pas les recevoir.
 *
 * - Full     : profil complet + mémoire pertinente. Modes conversationnels, où
 *              la réponse est personnalisée.
 * - Relevant : profil filtré sur la question courante + mémoire pertinente.
 *              Rédacteur du pipeline de recherche : seule la personnalisation
 *              qui change réellement la réponse est transmise.
 * - None     : aucune section personnelle. Évaluateur de suffisance, qui juge la
 *              qualité documentaire des sources et non la situation de
 *              l'utilisateur.
 */
enum ChatContextScope
{
    case Full;
    case Relevant;
    case None;
}
