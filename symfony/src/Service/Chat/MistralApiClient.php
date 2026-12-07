<?php

namespace App\Service\Chat;

use App\Exception\MistralApiException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client de l'API Mistral (mode pro, hébergée et payante) :
 * POST https://api.mistral.ai/v1/chat/completions, stream:false.
 * Timeout plus court que le local : le réseau hébergé répond en secondes.
 * La clé API n'est jamais journalisée ni incluse dans les exceptions.
 */
final readonly class MistralApiClient
{
    private const API_URL = 'https://api.mistral.ai/v1/chat/completions';
    private const TIMEOUT_SECONDS = 120;

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $mistralApiKey,
        private string $mistralModel,
    ) {
    }

    /** Clé API présente : le mode pro peut être sélectionné (admin « Chat IA »). */
    public function isConfigured(): bool
    {
        return trim($this->mistralApiKey) !== '';
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     * @param string|null $reasoningEffort « low », « medium » ou « high » pour
     *                                         les modèles de raisonnement ; null = défaut du modèle
     * @param int|null $timeoutSeconds timeout HTTP ; défaut 120 s. Le raisonnement
     *                                  sur un document entier peut durer plusieurs minutes :
     *                                  les complétions bureau passent 600 s (aligné sur le
     *                                  timeout 10m de l'ai-proxy du document server).
     * @return array{content: ?string, usage: array{prompt_tokens: int, completion_tokens: int}, tool_calls: ?array, finish_reason: ?string}
     *         content est null quand la réponse est un appel d'outils natif
     * @throws MistralApiException clé vide, 429 (rate-limit), réponse invalide ou injoignable
     */
    public function chat(array $messages, int $maxTokens = 4000, float $temperature = 0.2, ?string $reasoningEffort = null, ?int $timeoutSeconds = null): array
    {
        if (trim($this->mistralApiKey) === '') {
            throw new MistralApiException(
                MistralApiException::REASON_MISSING_KEY,
                'Mode pro indisponible : aucune clé API Mistral configurée (MISTRAL_API_KEY).',
            );
        }
        try {
            $payload = [
                'model' => $this->mistralModel,
                'messages' => $messages,
                'max_tokens' => $maxTokens,
                'temperature' => $temperature,
                'stream' => false,
            ];
            if ($reasoningEffort !== null) {
                $payload['reasoning_effort'] = $reasoningEffort;
            }
            $response = $this->httpClient->request('POST', self::API_URL, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->mistralApiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload,
                'timeout' => $timeoutSeconds ?? self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            if ($status === 429) {
                throw new MistralApiException(
                    MistralApiException::REASON_RATE_LIMIT,
                    'Quota ou rate-limit Mistral atteint, réessayez plus tard.',
                );
            }
            if ($status === 401 || $status === 403) {
                throw new MistralApiException(
                    MistralApiException::REASON_ERROR,
                    'Clé API Mistral refusée par le serveur.',
                );
            }
            $data = $response->toArray();
        } catch (MistralApiException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw new MistralApiException(MistralApiException::REASON_ERROR, 'API Mistral injoignable.', $e);
        } catch (ExceptionInterface $e) {
            throw new MistralApiException(MistralApiException::REASON_ERROR, 'Réponse invalide de l’API Mistral.', $e);
        }

        $choice = is_array($data['choices'][0] ?? null) ? $data['choices'][0] : [];
        $toolCalls = $choice['message']['tool_calls'] ?? null;
        if (!is_array($toolCalls) || $toolCalls === []) {
            $toolCalls = null;
        }
        $content = $this->extractText($choice['message']['content'] ?? null);
        if ($content === null && $toolCalls === null) {
            $finish = is_string($choice['finish_reason'] ?? null) ? $choice['finish_reason'] : 'inconnu';
            throw new MistralApiException(
                MistralApiException::REASON_ERROR,
                sprintf('Le modèle Mistral a renvoyé une réponse vide (finish_reason « %s »).', $finish),
            );
        }
        $usage = $data['usage'] ?? [];

        return [
            'content' => $content,
            'usage' => [
                'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            ],
            'tool_calls' => $toolCalls,
            'finish_reason' => is_string($choice['finish_reason'] ?? null) ? $choice['finish_reason'] : null,
        ];
    }

    /**
     * Variante streamée de chat() : POST avec stream:true, lecture SSE des
     * chunks OpenAI. Yield des événements :
     *   ['type' => 'token', 'content' => string] pour chaque morceau de texte,
     *   ['type' => 'usage', 'prompt_tokens' => int, 'completion_tokens' => int]
     *     en fin de flux (stream_options include_usage),
     *   ['type' => 'finish', 'finish_reason' => string] si présent.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @return \Generator<int, array<string, mixed>>
     * @throws MistralApiException clé vide, 429, réponse invalide ou injoignable
     */
    public function chatStream(array $messages, int $maxTokens = 4000, float $temperature = 0.2): \Generator
    {
        if (trim($this->mistralApiKey) === '') {
            throw new MistralApiException(
                MistralApiException::REASON_MISSING_KEY,
                'Mode pro indisponible : aucune clé API Mistral configurée (MISTRAL_API_KEY).',
            );
        }
        try {
            $response = $this->httpClient->request('POST', self::API_URL, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->mistralApiKey,
                    'Content-Type' => 'application/json',
                    'Accept' => 'text/event-stream',
                ],
                'json' => [
                    'model' => $this->mistralModel,
                    'messages' => $messages,
                    'max_tokens' => $maxTokens,
                    'temperature' => $temperature,
                    'stream' => true,
                    'stream_options' => ['include_usage' => true],
                ],
                'buffer' => false,
                'timeout' => self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            if ($status === 429) {
                throw new MistralApiException(
                    MistralApiException::REASON_RATE_LIMIT,
                    'Quota ou rate-limit Mistral atteint, réessayez plus tard.',
                );
            }
            if ($status === 401 || $status === 403) {
                throw new MistralApiException(
                    MistralApiException::REASON_ERROR,
                    'Clé API Mistral refusée par le serveur.',
                );
            }
            if ($status >= 400) {
                throw new MistralApiException(
                    MistralApiException::REASON_ERROR,
                    'L’API Mistral a renvoyé une erreur (HTTP '.$status.').',
                );
            }
            $decoder = new SseDecoder();
            foreach ($this->httpClient->stream($response) as $chunk) {
                if ($chunk->isFirst() || $chunk->isLast()) {
                    continue;
                }
                foreach ($decoder->feed($chunk->getContent()) as $data) {
                    yield from $this->parseStreamFrame($data);
                }
            }
            foreach ($decoder->flush() as $data) {
                yield from $this->parseStreamFrame($data);
            }
        } catch (MistralApiException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw new MistralApiException(MistralApiException::REASON_ERROR, 'API Mistral injoignable.', $e);
        } catch (ExceptionInterface $e) {
            throw new MistralApiException(MistralApiException::REASON_ERROR, 'Réponse invalide de l’API Mistral.', $e);
        }
    }

    /**
     * Transforme une frame « data » OpenAI streamée en événements token/usage/finish.
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseStreamFrame(string $data): array
    {
        if ($data === '[DONE]') {
            return [['type' => 'finish', 'finish_reason' => 'stop']];
        }
        try {
            $chunk = json_decode($data, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        $events = [];
        $usage = $chunk['usage'] ?? null;
        if (is_array($usage)) {
            $events[] = [
                'type' => 'usage',
                'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            ];
        }
        $choices = $chunk['choices'] ?? [];
        if (is_array($choices) && $choices !== []) {
            $choice = $choices[0];
            $raw = $choice['delta']['content'] ?? null;
            // Un delta est un morceau brut : pas de trim (un espace seul est du texte).
            $content = is_string($raw) ? $raw : $this->extractText($raw);
            if ($content !== null && $content !== '') {
                $events[] = ['type' => 'token', 'content' => $content];
            }
            $finishReason = $choice['finish_reason'] ?? null;
            if (is_string($finishReason) && $finishReason !== '') {
                $events[] = ['type' => 'finish', 'finish_reason' => $finishReason];
            }
        }

        return $events;
    }

    /**
     * Mistral renvoie content en chaîne, ou en tableau de parties quand le
     * modèle produit du raisonnement (parties « thinking » à ignorer, on ne
     * garde que les parties « text »).
     */
    private function extractText(mixed $content): ?string
    {
        if (is_string($content)) {
            return trim($content) === '' ? null : $content;
        }
        if (!is_array($content)) {
            return null;
        }
        $text = '';
        foreach ($content as $part) {
            if (is_array($part) && ($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        return trim($text) === '' ? null : $text;
    }
}
