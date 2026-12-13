<?php

namespace App\Service\Chat\MetaEngine;

use App\Enum\ChatMessageLevel;

/**
 * Domaines prioritaires de l'opérateur (onglet « Sources » du Minichat,
 * `chat_priority_engines`) : chaque entrée qui contient un point devient une
 * requête restreinte au domaine. C'est ce qui rend la priorité effective — sans
 * ce moteur, une entrée domaine ne fait que re-trier des résultats déjà trouvés.
 */
final readonly class PriorityDomainsMetaEngine implements ChatMetaEngineInterface
{
    public const ID = 'priority';
    /**
     * Un seul domaine par tour : SearXNG n'a que deux moteurs généraux
     * (DuckDuckGo et Google CSE), tous deux sensibles au débit — une requête
     * « site: » par tour suffit à faire remonter la priorité sans les saturer.
     */
    private const MAX_DOMAINS = 1;

    /**
     * Domaines déjà couverts par un moteur dédié : les requêter une seconde fois
     * en « site: » gaspillerait le seul appel disponible pour un domaine que
     * seule cette voie peut atteindre (reddit.com par exemple).
     */
    private const DEJA_COUVERTS = ['wikipedia.org', 'reddit.com'];

    public function __construct(private SiteScopedSearch $siteScopedSearch)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Domaines prioritaires (site:)';
    }

    public function description(): string
    {
        return 'Premier domaine prioritaire configuré dans l\'onglet « Sources » du Minichat (recherche restreinte à ce site).';
    }

    public function harvest(string $query, ChatMessageLevel $level, array $priorityEngines): array
    {
        $couverts = array_merge(self::DEJA_COUVERTS, GovFrMetaEngine::DOMAINS);
        $domains = array_values(array_filter(
            $priorityEngines,
            static fn (string $engine): bool => str_contains($engine, '.')
                && !in_array($engine, $couverts, true),
        ));

        return $this->siteScopedSearch->search($domains, trim($query), self::MAX_DOMAINS);
    }
}