<?php

namespace App\Service\Chat\MetaEngine;

use App\Enum\ChatMessageLevel;

/**
 * Sites publics français : ces sources ne remontent presque jamais d'une
 * recherche générale, alors qu'elles sont les seules à faire autorité sur une
 * question administrative, fiscale ou juridique. La liste est ordonnée : les
 * premières servent d'abord, le budget d'appels du tour tranche la fin.
 */
final readonly class GovFrMetaEngine implements ChatMetaEngineInterface
{
    public const ID = 'govfr';

    /** Domaines dans l'ordre d'utilité (le premier couvre le plus de demandes). */
    public const DOMAINS = [
        'service-public.fr',
        'legifrance.gouv.fr',
        'urssaf.fr',
        'impots.gouv.fr',
        'ameli.fr',
        'data.gouv.fr',
    ];
    /**
     * Un seul domaine par tour (le premier de la liste) : SearXNG n'a que
     * DuckDuckGo et Google CSE comme moteurs généraux, tous deux sensibles au
     * débit ; multiplier les requêtes « site: » les met en CAPTCHA/quota.
     */
    private const MAX_DOMAINS = 1;

    public function __construct(private SiteScopedSearch $siteScopedSearch)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Sites publics français (service-public.fr, Légifrance…)';
    }

    public function description(): string
    {
        return 'Sites publics français officiels — procédures administratives, droit, fiscalité, santé (service-public.fr, Légifrance, impots.gouv.fr, ameli.fr…).';
    }

    public function harvest(string $query, ChatMessageLevel $level, array $priorityEngines): array
    {
        return $this->siteScopedSearch->search(self::DOMAINS, trim($query), self::MAX_DOMAINS);
    }
}
