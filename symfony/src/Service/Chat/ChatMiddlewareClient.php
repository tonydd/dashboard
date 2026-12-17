<?php

namespace App\Service\Chat;

use App\Exception\ChatGenerationStopped;
use App\Exception\ChatMiddlewareException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client du middleware LLM local (POST /v1/chat/completions, compatible
 * OpenAI, stream:false). Ne fait jamais appel à /health dans le flux de
 * génération. Timeout large : la génération CPU peut durer plusieurs minutes.
 */
final readonly class ChatMiddlewareClient
{
    private const TIMEOUT_SECONDS = 600;
    private const CLIENT_ID = 'solar-advice';


    /**
     * Profil interne du middleware (planification des requêtes, résumés
     * mémoire) : pas un niveau de message exposé au Minichat, mais un profil
     * de paramètres LLM à part entière, éditable dans l'admin « Chat IA ».
     */
    public const PROFILE_INTERNAL = 'fast';

    /**
     * Profil des complétions « bureau » (Euro-Office) : raisonnement léger et
     * budget large côté middleware, éditable dans l'admin « Chat IA ».
     */
    public const PROFILE_OFFICE = 'office';

    /**
     * Profil interne de planification des relances (2e message et suivants) :
     * mêmes paramètres que « fast » avec raisonnement léger, pour que le modèle
     * décide correctement si une nouvelle recherche web est nécessaire.
     */
    public const PROFILE_INTERNAL_REASONING = 'fast_low';

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $researchMiddlewareUrl,
        private string $researchMiddlewareToken,
        private LoggerInterface $logger = new NullLogger(),
        private ?ChatMiddlewarePayloadLog $payloadLog = null,
        // Signal d'annulation coopérative (bouton Stop) : interrogé pendant la
        // lecture de la réponse, y compris pour les appels non streamés.
        private ?ChatGenerationCancellation $cancellation = null,
    ) {
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     * @param int $maxTokens plafond de tokens demandé — indicatif : le profil
     *        middleware ($level) remplace cette valeur quand il définit son
     *        propre max_tokens (invariant 2026-12-15, contrat
     *        dashboard--middleware-bridge--research-middleware--tunnel) ; les
     *        tokens de thinking comptent dans ce plafond.
     * @param string|null $level profil de génération local (standard|deep, ou profil interne « fast ») transmis
     *                           au middleware, qui applique les paramètres llama.cpp ; null = aucun
     * @param int|null $timeoutSeconds timeout HTTP de l'appel ; null = TIMEOUT_SECONDS par défaut
     *        (les appels court-critiques comme la prévision solaire passent 300)
     * @return string contenu textuel de la réponse
     * @throws ChatMiddlewareException sur 409 (occupé), 503 (indisponible) ou réponse invalide
     */
    public function chat(array $messages, int $maxTokens = 2000, float $temperature = 0.3, ?string $level = null, ?int $timeoutSeconds = null): string
    {
        // Quand une génération peut être annulée (worker du chat), l'appel est
        // consommé en flux même si l'appelant attend une réponse d'un bloc :
        // c'est la seule façon d'interrompre une génération de plusieurs minutes
        // (planification, évaluation) au moment du clic sur Stop, une lecture
        // bloquante ne rendant la main qu'à la fin. Hors génération annulable,
        // la lecture reste d'un seul bloc.
        if ($this->cancellation?->isArmed() === true) {
            $parts = [];
            foreach ($this->chatStream($messages, $maxTokens, $temperature, $level) as $event) {
                if (($event['type'] ?? null) === 'token' && is_string($event['content'] ?? null)) {
                    $parts[] = $event['content'];
                }
            }

            $content = implode('', $parts);
            if (trim($content) === '') {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Le modèle local a renvoyé une réponse vide.');
            }

            return $content;
        }

        $url = rtrim($this->researchMiddlewareUrl, '/').'/v1/chat/completions';
        $payload = [
            'model' => 'local',
            'messages' => $messages,
            'max_tokens' => $maxTokens,
            'temperature' => $temperature,
            'stream' => false,
            // Réemploi explicite du préfixe déjà en cache KV côté llama.cpp :
            // le défaut du serveur est déjà actif, on ne dépend pas de lui.
            'cache_prompt' => true,
        ];
        if ($level !== null) {
            $payload['level'] = $level;
        }
        $this->payloadLog?->record($payload);
        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->researchMiddlewareToken,
                    'Content-Type' => 'application/json',
                    'X-LLM-Client' => self::CLIENT_ID,
                ],
                'json' => $payload,
                'timeout' => $timeoutSeconds ?? self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            if ($status === 409) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_BUSY, 'Une génération est déjà en cours sur le modèle local.');
            }
            if ($status === 503) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_UNAVAILABLE, 'Le backend LLM local est indisponible.');
            }
            try {
                $data = json_decode($response->getContent(false), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Réponse invalide du middleware LLM.', $e);
            }
        } catch (ChatGenerationStopped | ChatMiddlewareException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_UNAVAILABLE, 'Middleware LLM injoignable.', $e);
        } catch (ExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Réponse invalide du middleware LLM.', $e);
        }

        $content = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Le modèle local a renvoyé une réponse vide.');
        }

        return $content;
    }

    /**
     * Variante streamée de chat() : POST avec stream:true, le middleware proxifie
     * telle quelle la réponse SSE de llama.cpp. Yield des événements :
     *   ['type' => 'token', 'content' => string] pour chaque jeton de texte,
     *   ['type' => 'finish', 'finish_reason' => string] à la fin de la génération,
     *   ['type' => 'usage', 'completion_tokens' => int, 'prompt_tokens' => int,
     *    'prompt_ms' => float, 'predicted_per_second' => float] en dernier, avec
     *   les mesures du moteur (stream_options.include_usage) : elles calibrent
     *   la progression et l'ETA des générations suivantes.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @return \Generator<int, array<string, mixed>>
     * @throws ChatMiddlewareException sur 409 (occupé), 503 (indisponible), 502 ou réponse invalide
     */
    public function chatStream(array $messages, int $maxTokens = 2000, float $temperature = 0.3, ?string $level = null): \Generator
    {
        $url = rtrim($this->researchMiddlewareUrl, '/').'/v1/chat/completions';
        $payload = [
            'model' => 'local',
            'messages' => $messages,
            'max_tokens' => $maxTokens,
            'temperature' => $temperature,
            'stream' => true,
            // Dernier événement du flux : usage (jetons réels) et timings (débits
            // mesurés) de llama.cpp — ignorés par les moteurs qui ne les gèrent pas.
            'stream_options' => ['include_usage' => true],
            'cache_prompt' => true,
        ];
        if ($level !== null) {
            $payload['level'] = $level;
        }
        $this->payloadLog?->record($payload);
        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->researchMiddlewareToken,
                    'Content-Type' => 'application/json',
                    'Accept' => 'text/event-stream',
                    'X-LLM-Client' => self::CLIENT_ID,
                ],
                'json' => $payload,
                'buffer' => false,
                'timeout' => self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            if ($status === 409) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_BUSY, 'Une génération est déjà en cours sur le modèle local.');
            }
            if ($status === 503) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_UNAVAILABLE, 'Le backend LLM local est indisponible.');
            }
            if ($status >= 400) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Le middleware LLM a renvoyé une erreur (HTTP '.$status.').');
            }
            $decoder = new SseDecoder();
            foreach ($this->httpClient->stream($response) as $chunk) {
                if ($this->cancellation?->shouldAbort()) {
                    // Annulation : on coupe la lecture, donc la génération côté
                    // middleware, au lieu d'attendre la fin du flux.
                    throw new ChatGenerationStopped();
                }
                if ($chunk->isFirst() || $chunk->isLast()) {
                    continue;
                }
                foreach ($decoder->feed($chunk->getContent()) as $data) {
                    yield from $this->parseCompletionFrame($data);
                }
            }
            foreach ($decoder->flush() as $data) {
                yield from $this->parseCompletionFrame($data);
            }
        } catch (ChatMiddlewareException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_UNAVAILABLE, 'Middleware LLM injoignable.', $e);
        } catch (ExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Réponse invalide du middleware LLM.', $e);
        }
    }

    /**
     * Transforme une frame « data » OpenAI streamée en événements token/finish/usage.
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseCompletionFrame(string $data): array
    {
        if ($data === '[DONE]') {
            return [['type' => 'finish', 'finish_reason' => 'stop']];
        }
        try {
            $chunk = json_decode($data, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        $choices = $chunk['choices'] ?? [];
        if (!is_array($choices) || $choices === []) {
            return $this->usageEvent(is_array($chunk) ? $chunk : []);
        }
        $choice = $choices[0];
        $events = [];
        $delta = $choice['delta'] ?? [];
        $content = $delta['content'] ?? '';
        if (is_array($content)) {
            // content en parties (ex. reasoning) : on ne garde que le texte.
            $content = implode('', array_map(
                static fn ($part) => is_array($part) && ($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null) ? $part['text'] : '',
                $content,
            ));
        }
        if (is_string($content) && $content !== '') {
            $events[] = ['type' => 'token', 'content' => $content];
        }
        $finishReason = $choice['finish_reason'] ?? null;
        if (is_string($finishReason) && $finishReason !== '') {
            $events[] = ['type' => 'finish', 'finish_reason' => $finishReason];
        }

        return $events;
    }

    /**
     * Événement « usage » du dernier morceau du flux (choix vide) : jetons réels
     * et débits mesurés par llama.cpp. Vide si le moteur ne les renvoie pas.
     *
     * `cached_tokens` (prompt_tokens_details) est le nombre de jetons de prompt
     * réemployés depuis le cache KV : c'est la mesure directe de l'efficacité
     * du préfixe stable (voir docs/PROMPT_CACHE.md). Journalisé à chaque
     * génération locale pour qu'une régression soit visible sans sonde.
     *
     * @param array<string, mixed> $chunk
     * @return array<int, array<string, mixed>>
     */
    private function usageEvent(array $chunk): array
    {
        $usage = is_array($chunk['usage'] ?? null) ? $chunk['usage'] : [];
        $timings = is_array($chunk['timings'] ?? null) ? $chunk['timings'] : [];
        if (($usage['completion_tokens'] ?? null) === null && ($timings['predicted_n'] ?? null) === null) {
            return [];
        }

        $promptTokens = (int) ($usage['prompt_tokens'] ?? $timings['prompt_n'] ?? 0);
        $cachedTokens = (int) ($usage['prompt_tokens_details']['cached_tokens'] ?? 0);
        if ($promptTokens > 0) {
            $this->logger->info('llama KV cache: {cached}/{prompt} prompt tokens reused', [
                'cached' => $cachedTokens,
                'prompt' => $promptTokens,
            ]);
        }

        return [[
            'type' => 'usage',
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? $timings['predicted_n'] ?? 0),
            'prompt_tokens' => $promptTokens,
            'cached_tokens' => $cachedTokens,
            'prompt_ms' => (float) ($timings['prompt_ms'] ?? 0.0),
            'predicted_per_second' => (float) ($timings['predicted_per_second'] ?? 0.0),
        ]];
    }

    /**
     * Recherche web via le proxy SearXNG du middleware (GET /search, format=json forcé).
     *
     * @param string|null $engines liste de moteurs SearXNG prioritaires (ex. "wikipedia,reddit"), null = recherche générale
     * @param string|null $language code de langue SearXNG (ex. "fr-FR") transmis tel quel au proxy /search
     *                              pour biaiser les résultats vers cette langue/pays
     * @param string|null $categories catégorie SearXNG (ex. "shopping" : moteurs produits du serveur),
     *                                 null = catégorie par défaut (recherche générale)
     * @return array<int, array<string, mixed>> entrées du champ "results" de SearXNG
     * @throws ChatMiddlewareException sur erreur HTTP ou réponse invalide
     */
    public function search(string $query, int $maxResults = 10, ?string $engines = null, ?string $language = null, ?string $categories = null): array
    {
        $url = rtrim($this->researchMiddlewareUrl, '/').'/search';
        $queryParams = ['q' => $query, 'format' => 'json'];
        if ($engines !== null && $engines !== '') {
            $queryParams['engines'] = $engines;
        }
        if ($language !== null && $language !== '') {
            $queryParams['language'] = $language;
        }
        if ($categories !== null && $categories !== '') {
            $queryParams['categories'] = $categories;
        }
        try {
            $response = $this->httpClient->request('GET', $url, [
                'headers' => ['Authorization' => 'Bearer '.$this->researchMiddlewareToken],
                'query' => $queryParams,
                'timeout' => 60,
            ]);
            $status = $response->getStatusCode();
            if ($status >= 400) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'La recherche web a échoué (HTTP '.$status.').');
            }
            $data = $response->toArray();
        } catch (ChatMiddlewareException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_UNAVAILABLE, 'Middleware LLM injoignable.', $e);
        } catch (ExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Réponse invalide du middleware LLM.', $e);
        }

        $results = $data['results'] ?? [];

        return is_array($results) ? array_slice($results, 0, $maxResults) : [];
    }

    /**
     * Recherche web en lot : toutes les requêtes partent avant la première
     * lecture de réponse (HttpClient est asynchrone), ce qui permet aux
     * méta-moteurs d'interroger plusieurs domaines dans le temps d'un seul.
     *
     * @param array<int, array{query: string, max?: int, engines?: string|null, language?: string|null, categories?: string|null}> $specs
     *
     * @return array<int, array<int, array<string, mixed>>> résultats par entrée du lot ; une entrée en échec est vide
     */
    public function searchBatch(array $specs, int $timeout = 60): array
    {
        $url = rtrim($this->researchMiddlewareUrl, '/').'/search';
        $responses = [];
        foreach ($specs as $index => $spec) {
            $queryParams = ['q' => (string) ($spec['query'] ?? ''), 'format' => 'json'];
            foreach (['engines', 'language', 'categories'] as $name) {
                $value = $spec[$name] ?? null;
                if (is_string($value) && $value !== '') {
                    $queryParams[$name] = $value;
                }
            }
            try {
                $responses[$index] = $this->httpClient->request('GET', $url, [
                    'headers' => ['Authorization' => 'Bearer '.$this->researchMiddlewareToken],
                    'query' => $queryParams,
                    'timeout' => $timeout,
                ]);
            } catch (TransportExceptionInterface $e) {
                $this->logger->warning('Recherche web en lot indisponible.', ['exception' => $e]);
            }
        }

        $results = [];
        foreach ($responses as $index => $response) {
            $results[$index] = [];
            try {
                if ($response->getStatusCode() >= 400) {
                    continue;
                }
                $data = $response->toArray(false);
            } catch (ExceptionInterface $e) {
                $this->logger->warning('Réponse de recherche web en lot invalide.', ['exception' => $e]);

                continue;
            }
            $rows = $data['results'] ?? [];
            $results[$index] = is_array($rows)
                ? array_slice($rows, 0, (int) ($specs[$index]['max'] ?? 10))
                : [];
        }

        return $results;
    }

    /**
     * Recherche produits via le métamoteur shopping du middleware (GET /shopping,
     * proxy du service Node + Chromium headless du serveur home). Timeout large :
     * le rendu séquentiel de plusieurs sites peut prendre plusieurs dizaines de
     * secondes ; un site bloqué (anti-bot) est renvoyé en échec dans "sites"
     * sans faire échouer la requête.
     *
     * @param array<int, string> $sites sites à interroger (ex. ["amazon.fr", "cdiscount.com"])
     * @return array{query: string, results: array<int, array<string, mixed>>, sites: array<int, array<string, mixed>>, cached: bool, tookMs: int}
     * @throws ChatMiddlewareException sur erreur HTTP ou réponse invalide
     */
    public function shopping(string $query, array $sites, int $max = 8): array
    {
        $url = rtrim($this->researchMiddlewareUrl, '/').'/shopping';
        try {
            $response = $this->httpClient->request('GET', $url, [
                'headers' => ['Authorization' => 'Bearer '.$this->researchMiddlewareToken],
                'query' => [
                    'q' => $query,
                    'sites' => implode(',', $sites),
                    'max' => $max,
                ],
                'timeout' => 130,
            ]);
            $status = $response->getStatusCode();
            if ($status >= 400) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'La recherche shopping a échoué (HTTP '.$status.').');
            }
            $data = $response->toArray();
        } catch (ChatMiddlewareException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_UNAVAILABLE, 'Middleware LLM injoignable.', $e);
        } catch (ExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Réponse invalide du métamoteur shopping.', $e);
        }
        $results = $data['results'] ?? [];
        $data['results'] = is_array($results) ? $results : [];
        $siteStatuses = $data['sites'] ?? [];
        $data['sites'] = is_array($siteStatuses) ? $siteStatuses : [];

        return $data;
    }

    /**
     * Recherche Reddit via la route /reddit du middleware. Reddit a fermé la
     * création d'applications OAuth en self-service et bloque le `.json` non
     * authentifié (403 même depuis une IP résidentielle, mesuré) ; le middleware
     * combine donc SearXNG (`site:reddit.com`) et l'archive publique Arctic Shift.
     *
     * @return array<int, array{id?: mixed, title: string, url: string, subreddit?: mixed, score?: mixed, comments?: mixed, content: string}>
     *
     * @throws ChatMiddlewareException 502 = SearXNG ou l'archive indisponible, sinon erreur HTTP ou réponse invalide
     */
    public function reddit(string $query, int $maxResults = 5): array
    {
        $url = rtrim($this->researchMiddlewareUrl, '/').'/reddit';
        try {
            $response = $this->httpClient->request('GET', $url, [
                'headers' => ['Authorization' => 'Bearer '.$this->researchMiddlewareToken],
                'query' => ['q' => $query, 'limit' => $maxResults],
                'timeout' => 25,
            ]);
            $status = $response->getStatusCode();
            if ($status >= 400) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'La recherche Reddit a échoué (HTTP '.$status.').');
            }
            $data = $response->toArray();
        } catch (ChatMiddlewareException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_UNAVAILABLE, 'Middleware LLM injoignable.', $e);
        } catch (ExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Réponse Reddit invalide.', $e);
        }

        $results = $data['results'] ?? [];

        return is_array($results) ? array_slice($results, 0, $maxResults) : [];
    }

    /**
     * Extraction du texte principal de pages web via le middleware (trafilatura,
     * cache côté serveur). Ne passe pas par le verrou de génération : aucune
     * contention avec le LLM. Une URL ratée est renvoyée avec ok=false —
     * l'appelant retombe sur l'extrait du moteur de recherche.
     *
     * @param array<int, string> $urls
     * @return array<int, array{url: string, final_url?: string, ok: bool, text?: string}>
     * @throws ChatMiddlewareException sur erreur HTTP ou réponse invalide
     */
    public function extract(array $urls, int $maxChars = 2000): array
    {
        $url = rtrim($this->researchMiddlewareUrl, '/').'/extract';
        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->researchMiddlewareToken,
                    'Content-Type' => 'application/json',
                ],
                'json' => ['urls' => array_values($urls), 'max_chars' => $maxChars],
                'timeout' => 60,
            ]);
            $status = $response->getStatusCode();
            if ($status >= 400) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'L\'extraction des pages a échoué (HTTP '.$status.').');
            }
            $data = $response->toArray();
        } catch (ChatMiddlewareException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_UNAVAILABLE, 'Middleware LLM injoignable.', $e);
        } catch (ExceptionInterface $e) {
            throw new ChatMiddlewareException(ChatMiddlewareException::REASON_ERROR, 'Réponse invalide du middleware LLM.', $e);
        }

        $extracts = $data['extracts'] ?? [];

        return is_array($extracts) ? $extracts : [];
    }
}
