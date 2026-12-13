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
    /** Trois domaines suffisent : le quota du niveau tranche ensuite. */
    private const MAX_DOMAINS = 3;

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

    public function harvest(array $queries, ChatMessageLevel $level, array $priorityEngines): array
    {
        $domains = array_values(array_filter(
            $priorityEngines,
            static fn (string $engine): bool => str_contains($engine, '.'),
        ));

        return $this->siteScopedSearch->search($domains, (string) ($queries[0] ?? ''), self::MAX_DOMAINS);
    }
}
