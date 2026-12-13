<?php

namespace App\Service\Chat\MetaEngine;

use App\Service\Chat\ChatMiddlewareClient;
use App\Service\Chat\ChatResearchService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Recherche SearXNG restreinte à un domaine (« site: »), lancée en parallèle et
 * mise en cache. C'est le seul mécanisme qui force un domaine prioritaire à
 * remonter : le paramètre « engines » de SearXNG ne connaît que des noms de
 * moteurs, pas des domaines (cf. ChatResearchService::searchWeb()).
 *
 * « site: » n'est pas une syntaxe SearXNG : elle est relayée aux moteurs qui la
 * supportent (Google, Bing, DuckDuckGo…). Un moteur qui l'ignore renvoie des
 * résultats hors domaine, d'où le contrôle d'hôte systématique ci-dessous.
 */
final readonly class SiteScopedSearch
{
    /** Appels HTTP maximum pour un même tour, tous domaines confondus. */
    public const MAX_CALLS_PER_TURN = 6;
    /** Résultats demandés par domaine : le quota du niveau tranche ensuite. */
    public const RESULTS_PER_CALL = 4;
    /** Deux questions proches réutilisent le même appel : 0 jeton, 0 latence. */
    public const CACHE_TTL_SECONDS = 1800;
    /** Délai au-delà duquel on renonce : la recherche générale suffit. */
    public const TIMEOUT_SECONDS = 6;
    /** Longueur d'extrait conservée : le bloc « sources » est déjà plafonné. */
    private const MAX_CHARS_PER_RESULT = 600;

    /**
     * @param string|null $siteEngines moteurs SearXNG connus pour honorer
     *                                 « site: » (liste séparée par des virgules),
     *                                 null = tous les moteurs activés du serveur
     */
    public function __construct(
        private ChatMiddlewareClient $middlewareClient,
        private CacheInterface $cache,
        private LoggerInterface $logger = new NullLogger(),
        private ?string $siteEngines = null,
    ) {
    }

    /**
     * @param array<int, string> $domains domaines à forcer, dans l'ordre de priorité
     *
     * @return array<int, array{title: string, url: string, content: string}>
     */
    public function search(array $domains, string $query, int $maxDomains): array
    {
        $domains = array_slice(array_values(array_unique(array_filter(
            $domains,
            static fn (string $domain): bool => trim($domain) !== '',
        ))), 0, min($maxDomains, self::MAX_CALLS_PER_TURN));
        $query = trim($query);
        if ($domains === [] || $query === '') {
            return [];
        }

        $rows = [];
        $misses = [];
        foreach ($domains as $domain) {
            $item = $this->cache->getItem($this->cacheKey($domain, $query));
            if ($item->isHit() && is_array($item->get())) {
                $rows[$domain] = $item->get();

                continue;
            }
            $misses[$domain] = $item;
        }

        if ($misses !== []) {
            $specs = [];
            foreach (array_keys($misses) as $domain) {
                $specs[] = [
                    'query' => sprintf('site:%s %s', $domain, $query),
                    'max' => self::RESULTS_PER_CALL,
                    'engines' => $this->siteEngines,
                    'language' => ChatResearchService::SEARXNG_LANGUAGE,
                    'timeout' => self::TIMEOUT_SECONDS,
                ];
            }
            try {
                $batches = $this->middlewareClient->searchBatch($specs, self::TIMEOUT_SECONDS);
            } catch (\Throwable $e) {
                // Méta-moteur indisponible : le pool général reste la seule matière.
                $this->logger->warning('Méta-moteurs : recherche de domaine indisponible.', ['exception' => $e]);

                return [];
            }
            $index = 0;
            foreach ($misses as $domain => $item) {
                $kept = $this->keepDomain($batches[$index] ?? [], $domain);
                ++$index;
                $item->set($kept);
                $item->expiresAfter(self::CACHE_TTL_SECONDS);
                $this->cache->save($item);
                $rows[$domain] = $kept;
            }
        }

        $sources = [];
        foreach ($domains as $domain) {
            foreach ($rows[$domain] ?? [] as $row) {
                $sources[] = $row;
            }
        }

        return $sources;
    }

    /**
     * Ne garde que les résultats réellement servis par le domaine demandé : un
     * moteur qui ignore « site: » renvoie du bruit qu'il ne faut pas injecter.
     *
     * @param array<int, array<string, mixed>> $results
     *
     * @return array<int, array{title: string, url: string, content: string}>
     */
    private function keepDomain(array $results, string $domain): array
    {
        $kept = [];
        foreach ($results as $result) {
            if (!is_array($result) || !is_string($result['url'] ?? null)) {
                continue;
            }
            $host = parse_url($result['url'], PHP_URL_HOST);
            if (!is_string($host)) {
                continue;
            }
            $host = strtolower($host);
            if ($host !== $domain && !str_ends_with($host, '.'.$domain)) {
                continue;
            }
            $kept[] = [
                'title' => mb_substr((string) ($result['title'] ?? $result['url']), 0, 200),
                'url' => $result['url'],
                'content' => mb_substr(trim((string) ($result['content'] ?? '')), 0, self::MAX_CHARS_PER_RESULT),
            ];
            if (count($kept) >= self::RESULTS_PER_CALL) {
                break;
            }
        }

        return $kept;
    }

    private function cacheKey(string $domain, string $query): string
    {
        return 'chat_meta_site_'.sha1($domain.'|'.$query);
    }
}
