<?php

namespace App\Service\Chat\MetaEngine;

use App\Enum\ChatMessageLevel;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Wikipédia francophone via l'API MediaWiki (action=query&list=search) : appel
 * HTTP direct, structuré, sans clé ni quota applicatif — Wikipédia ne dépend
 * donc ni des moteurs SearXNG activés, ni de leur classement.
 */
final readonly class WikipediaMetaEngine implements ChatMetaEngineInterface
{
    public const ID = 'wikipedia';

    private const ENDPOINT = 'https://fr.wikipedia.org/w/api.php';
    /** Politique Wikimedia : un User-Agent descriptif est exigé. */
    private const USER_AGENT = 'Minichat/1.0 (dashboard personnel; recherche documentaire)';
    private const RESULTS = 3;
    private const MAX_CHARS = 600;
    private const TIMEOUT_SECONDS = 6;
    /**
     * Les résultats d'une recherche MediaWiki bougent très lentement ; 7 jours
     * évitent de rappeler l'API à chaque tour. L'appel part directement d'ici
     * (hors middleware), donc ce cache applicatif est la seule persistance
     * disponible.
     */
    private const CACHE_TTL_SECONDS = 604800;

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheInterface $cache,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Wikipédia (API MediaWiki)';
    }

    public function description(): string
    {
        return 'Wikipédia francophone — définitions, notions générales, contexte encyclopédique et dates.';
    }

    public function harvest(string $query, ChatMessageLevel $level, array $priorityEngines): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $item = $this->cache->getItem('chat_meta_wikipedia_'.sha1($query));
        if ($item->isHit() && is_array($item->get())) {
            return $item->get();
        }

        try {
            $response = $this->httpClient->request('GET', self::ENDPOINT, [
                'headers' => ['User-Agent' => self::USER_AGENT],
                'query' => [
                    'action' => 'query',
                    'list' => 'search',
                    'srsearch' => $query,
                    'srlimit' => self::RESULTS,
                    'srprop' => 'snippet',
                    'format' => 'json',
                    'formatversion' => 2,
                    'utf8' => 1,
                ],
                'timeout' => self::TIMEOUT_SECONDS,
            ]);
            $data = $response->toArray(false);
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Méta-moteur Wikipédia indisponible.', ['exception' => $e]);

            return [];
        }

        $sources = [];
        foreach ($data['query']['search'] ?? [] as $result) {
            if (!is_array($result) || !is_string($result['title'] ?? null)) {
                continue;
            }
            $title = $result['title'];
            $sources[] = [
                'title' => 'Wikipédia — '.mb_substr($title, 0, 190),
                'url' => 'https://fr.wikipedia.org/wiki/'.rawurlencode(str_replace(' ', '_', $title)),
                'content' => $this->snippet($result['snippet'] ?? ''),
            ];
            if (count($sources) >= self::RESULTS) {
                break;
            }
        }

        $item->set($sources);
        $item->expiresAfter(self::CACHE_TTL_SECONDS);
        $this->cache->save($item);

        return $sources;
    }

    /** L'extrait MediaWiki est du HTML (surlignage des termes) : texte brut ici. */
    private function snippet(mixed $snippet): string
    {
        $text = is_string($snippet) ? html_entity_decode(strip_tags($snippet), ENT_QUOTES | ENT_HTML5) : '';

        return mb_substr(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 0, self::MAX_CHARS);
    }
}
