<?php

namespace App\Service\Chat\MetaEngine;

use App\Enum\ChatMessageLevel;
use App\Exception\ChatMiddlewareException;
use App\Service\Chat\ChatMiddlewareClient;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Reddit via la route `/reddit` du research-middleware.
 *
 * Pourquoi passer par le middleware : Reddit a fermé la création d'applications
 * OAuth en self-service et bloque le `.json` non authentifié (403 même depuis une
 * IP résidentielle, mesuré le 2026-12-13). Le middleware combine donc deux
 * sources ouvertes — SearXNG comme index (`site:reddit.com`) et l'archive
 * publique Arctic Shift pour le texte des posts — et renvoie déjà le selftext,
 * le score et le nombre de commentaires.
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
        return 'Reddit (fils et discussions)';
    }

    public function description(): string
    {
        return "Retours d'expérience d'utilisateurs — avis, problèmes vécus, comparaisons de matériel ou de logiciels (discussions Reddit).";
    }

    public function harvest(string $query, ChatMessageLevel $level, array $priorityEngines): array
    {
        $query = trim($query);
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
