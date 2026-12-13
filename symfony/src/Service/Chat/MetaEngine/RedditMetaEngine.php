<?php

namespace App\Service\Chat\MetaEngine;

use App\Enum\ChatMessageLevel;
use App\Exception\ChatMiddlewareException;
use App\Service\Chat\ChatMiddlewareClient;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Reddit via la route `/reddit` du research-middleware (OAuth
 * « client_credentials » côté home-server, lecture publique).
 *
 * Pourquoi passer par le middleware : l'API Reddit exige OAuth et bloque les IP
 * de datacenter, et le `.json` non authentifié renvoie 403 même depuis une IP
 * résidentielle (mesuré le 2026-12-13). Le contenu du post (selftext) arrive donc
 * d'un appel authentifié parti du home-server, au lieu d'un extrait de moteur.
 */
final readonly class RedditMetaEngine implements ChatMetaEngineInterface
{
    public const ID = 'reddit';
    /** La registry plafonne à deux sources par moteur ; deux fils suffisent. */
    private const MAX_RESULTS = 2;

    public function __construct(
        private ChatMiddlewareClient $middlewareClient,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Reddit (API OAuth, contenu des posts)';
    }

    public function harvest(array $queries, ChatMessageLevel $level, array $priorityEngines): array
    {
        $query = trim((string) ($queries[0] ?? ''));
        if ($query === '') {
            return [];
        }

        try {
            $results = $this->middlewareClient->reddit($query, 4);
        } catch (ChatMiddlewareException $e) {
            // Non configuré (503), quota ou panne : la recherche web reste la matière.
            $this->logger->info('Méta-moteur Reddit indisponible pour ce tour.', ['exception' => $e]);

            return [];
        }

        $sources = [];
        foreach ($results as $result) {
            if (!is_array($result) || !is_string($result['url'] ?? null) || !is_string($result['title'] ?? null)) {
                continue;
            }
            if ($result['title'] === '') {
                continue;
            }
            $sources[] = [
                'title' => mb_substr($result['title'], 0, 200),
                'url' => $result['url'],
                'content' => $this->content($result),
            ];
            if (count($sources) >= self::MAX_RESULTS) {
                break;
            }
        }

        return $sources;
    }

    /**
     * Contexte du fil (sous-reddit, score, activité) puis texte du post : le
     * modèle doit pouvoir juger de la pertinence, pas seulement lire un extrait.
     *
     * @param array<string, mixed> $result
     */
    private function content(array $result): string
    {
        $parts = [];
        if (is_string($result['subreddit'] ?? null) && $result['subreddit'] !== '') {
            $parts[] = 'r/'.$result['subreddit'];
        }
        if (is_numeric($result['score'] ?? null)) {
            $parts[] = 'score '.(int) $result['score'];
        }
        if (is_numeric($result['comments'] ?? null)) {
            $parts[] = (int) $result['comments'].' commentaires';
        }
        $header = $parts === []
            ? 'Discussion Reddit.'
            : 'Discussion Reddit ('.implode(', ', $parts).').';
        $text = trim((string) ($result['content'] ?? ''));

        return $text === '' ? $header : $header.' '.$text;
    }
}
