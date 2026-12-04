<?php

namespace App\Service\Chat;

use App\Entity\ChatConversation;
use App\Entity\ChatMessage;
use App\Enum\ChatMessageLevel;
use App\Enum\ChatMessageRole;
use App\Enum\KeyValueKey;
use App\Repository\ChatMessageRepository;
use App\Repository\KeyValueRepository;

/**
 * Pipeline local de Minichat (tous les modes « local », pilotés par le niveau
 * rapide/standard/avancé) :
 *   1. planification : le LLM reformule la question en requêtes SearXNG
 *      (en mode rapide, la question elle-même est utilisée directement) ;
 *   2. recherche : GET /search du middleware (proxy SearXNG) pour chaque
 *      requête, sources dédupliquées par URL et bornées selon le niveau ;
 *   3. synthèse : le LLM rédige une réponse en français en citant les sources
 *      entre crochets [n], avec l'historique récent en contexte (questions de
 *      suivi). Le niveau fixe aussi les paramètres de génération côté
 *      middleware (max_tokens, reasoning_effort).
 *
 * Règles par niveau :
 *   - rapide   : 1 requête, ≤ 3 sources, réponse ≤ 128 mots, sans reasoning ;
 *   - standard : ≤ 3 requêtes, 3 à 5 sources, réponse ≤ 300 mots, sans reasoning ;
 *   - avancé   : ≤ 5 requêtes, sources non limitées (borne technique de contexte),
 *                réponse sans limite de taille, reasoning activé.
 *
 * Le contenu produit est persisté sur le message, les sources (id/titre/url)
 * dans le champ JSON dédié.
 */
final readonly class ChatResearchService
{
    /** Borne technique en mode avancé : 15 sources × ~1200 caractères tiennent dans le contexte (32k). */
    private const MAX_SOURCES_DEEP = 15;
    private const RESULTS_PER_QUERY = 5;
    private const MAX_CHARS_PER_SOURCE = 1200;
    private const HISTORY_MESSAGES = 8;

    /** Moteurs SearXNG prioritaires par défaut (Wikipédia, Reddit) si aucune préférence enregistrée. */
    private const DEFAULT_PRIORITY_ENGINES = ['wikipedia', 'reddit'];

    private const PLAN_SYSTEM_PROMPT = <<<'PROMPT'
Tu prépares des recherches web pour répondre à une question. Réponds UNIQUEMENT avec un objet JSON
de la forme {"queries": ["requête 1", "requête 2"]}, contenant entre 1 et 5 requêtes courtes, précises
et indépendantes (pas de doublons). Sans texte autour, sans explication.
PROMPT;

    private const SYNTHESIS_SYSTEM_PROMPT = <<<'PROMPT'
Tu es un assistant de recherche web. Tu réponds en français, de façon structurée et factuelle.
- Cite les sources utilisées entre crochets, par ex. [1] ou [2][3], en t'appuyant uniquement sur les extraits fournis.
- Si les sources se contredisent, expose clairement la contradiction et cite les deux côtés.
- Distingue faits établis, affirmations des sources et déductions.
- Si les éléments sont insuffisants, dis-le explicitement plutôt que d'inventer.
- Ne prétends pas avoir vérifié une information au-delà des extraits transmis.
PROMPT;

    public function __construct(
        private ChatMiddlewareClient $middlewareClient,
        private ChatMessageRepository $messages,
        private KeyValueRepository $keyValues,
    ) {
    }

    /** @return array<int, string> moteurs prioritaires configurés (défaut : wikipedia, reddit). */
    public function priorityEngines(): array
    {
        $stored = $this->keyValues->getValue(KeyValueKey::ChatPriorityEngines);
        if (!is_array($stored)) {
            return self::DEFAULT_PRIORITY_ENGINES;
        }
        $engines = array_values(array_filter(
            array_map(static fn ($e) => is_string($e) ? strtolower(trim($e)) : '', $stored),
            static fn (string $e) => $e !== '',
        ));

        return $engines === [] ? self::DEFAULT_PRIORITY_ENGINES : $engines;
    }

    /**
     * @return array{content: string, sources: array<int, array{id: int, title: string, url: string}>}
     */
    public function run(ChatMessage $assistantMessage): array
    {
        $conversation = $assistantMessage->getConversation();
        $level = $assistantMessage->getLevel();
        $question = $this->lastUserQuestion($conversation);
        $queries = $this->planQueries($question, $level);
        $sources = $this->searchWeb($queries, $level);
        $content = $this->synthesize($question, $queries, $sources, $conversation, $level);

        return [
            'content' => $content,
            'sources' => array_map(
                static fn (array $source): array => [
                    'id' => $source['id'],
                    'title' => $source['title'],
                    'url' => $source['url'],
                ],
                $sources,
            ),
        ];
    }

    private function lastUserQuestion(ChatConversation $conversation): string
    {
        foreach (array_reverse($this->messages->findByConversationOrdered($conversation)) as $message) {
            if ($message->getRole() === ChatMessageRole::User && trim($message->getContent()) !== '') {
                return $message->getContent();
            }
        }

        return '';
    }

    /** @return array<int, string> */
    private function planQueries(string $question, ChatMessageLevel $level): array
    {
        if (trim($question) === '') {
            return [];
        }
        // Mode rapide : la question sert directement de requête (1 seule recherche).
        if ($level === ChatMessageLevel::Fast) {
            return [$question];
        }
        $maxQueries = $level === ChatMessageLevel::Deep ? 5 : 3;
        $raw = $this->middlewareClient->chat(
            [
                ['role' => 'system', 'content' => self::PLAN_SYSTEM_PROMPT],
                ['role' => 'user', 'content' => $question],
            ],
            300,
            0.2,
            ChatMessageLevel::Fast->value,
        );
        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [$question];
        }
        $queries = $data['queries'] ?? [];
        if (!is_array($queries)) {
            return [$question];
        }
        $clean = array_values(array_filter(
            array_map(static fn ($q) => is_string($q) ? trim($q) : '', $queries),
            static fn (string $q) => $q !== '',
        ));

        return array_slice($clean === [] ? [$question] : $clean, 0, $maxQueries);
    }

    /**
     * @param array<int, string> $queries
     * @return array<int, array{id: int, title: string, url: string, content: string}>
     */
    private function searchWeb(array $queries, ChatMessageLevel $level): array
    {
        // Rapide : 3 sources max ; standard : 5 max (3 à 5 selon les résultats) ; avancé : borne technique.
        $maxSources = match ($level) {
            ChatMessageLevel::Fast => 3,
            ChatMessageLevel::Standard => 5,
            ChatMessageLevel::Deep => self::MAX_SOURCES_DEEP,
        };
        $sources = [];
        $seenUrls = [];
        $addResult = function (array $result) use (&$sources, &$seenUrls, $maxSources): bool {
            $url = is_string($result['url'] ?? null) ? $result['url'] : '';
            if ($url === '' || isset($seenUrls[$url])) {
                return true;
            }
            $seenUrls[$url] = true;
            $sources[] = [
                'id' => count($sources) + 1,
                'title' => is_string($result['title'] ?? null) && $result['title'] !== '' ? $result['title'] : $url,
                'url' => $url,
                'content' => mb_substr((string) ($result['content'] ?? ''), 0, self::MAX_CHARS_PER_SOURCE),
            ];

            return count($sources) < $maxSources;
        };
        // 1er passage : moteurs prioritaires (wikipedia, reddit, …) si configurés.
        $priorityEngines = implode(',', $this->priorityEngines());
        foreach ($queries as $query) {
            foreach ($this->middlewareClient->search($query, self::RESULTS_PER_QUERY, $priorityEngines) as $result) {
                if (!$addResult($result)) {
                    return $sources;
                }
            }
        }
        // 2e passage : recherche générale pour compléter jusqu'à la borne du niveau.
        foreach ($queries as $query) {
            foreach ($this->middlewareClient->search($query, self::RESULTS_PER_QUERY) as $result) {
                if (!$addResult($result)) {
                    return $sources;
                }
            }
        }

        return $sources;
    }

    /**
     * @param array<int, string> $queries
     * @param array<int, array{id: int, title: string, url: string, content: string}> $sources
     */
    private function synthesize(string $question, array $queries, array $sources, ChatConversation $conversation, ChatMessageLevel $level): string
    {
        $sourceBlocks = [];
        foreach ($sources as $source) {
            $sourceBlocks[] = sprintf("[%d] %s — %s\n%s", $source['id'], $source['title'], $source['url'], $source['content']);
        }
        // Historique récent pour gérer les questions de suivi (« et pour X ? »).
        $history = array_slice($this->messages->findByConversationOrdered($conversation), -self::HISTORY_MESSAGES);
        $historyLines = [];
        foreach ($history as $message) {
            if (trim($message->getContent()) === '') {
                continue;
            }
            $historyLines[] = ($message->getRole() === ChatMessageRole::User ? 'Utilisateur' : 'Assistant').' : '.$message->getContent();
        }
        $lengthRule = match ($level) {
            ChatMessageLevel::Fast => 'Réponds directement en 128 mots maximum, avec au plus trois points essentiels. Retire les répétitions et les détails secondaires.',
            ChatMessageLevel::Standard => 'Réponds directement en 300 mots maximum, sans répétitions inutiles.',
            ChatMessageLevel::Deep => "Donne une synthèse structurée, puis une courte section « Limites et points à vérifier ». Pas de limite de taille.",
        };
        $user = "QUESTION :\n".$question."\n\n"
            ."REQUÊTES EFFECTUÉES :\n- ".implode("\n- ", $queries === [] ? [$question] : $queries)."\n\n"
            ."SOURCES ET EXTRAITS :\n".(implode("\n\n", $sourceBlocks) ?: '(aucune source)')."\n\n"
            .($historyLines === [] ? '' : "HISTORIQUE DE LA CONVERSATION :\n".implode("\n", $historyLines)."\n\n")
            .$lengthRule." Cite les sources utiles entre crochets.";

        return $this->middlewareClient->chat(
            [
                ['role' => 'system', 'content' => self::SYNTHESIS_SYSTEM_PROMPT],
                ['role' => 'user', 'content' => $user],
            ],
            2000,
            0.3,
            $level->value,
        );
    }
}
