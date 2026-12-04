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

    /**
     * @param array<int, array{role: string, content: string}> $messages
     * @return array{content: string, usage: array{prompt_tokens: int, completion_tokens: int}}
     * @throws MistralApiException clé vide, 429 (rate-limit), réponse invalide ou injoignable
     */
    public function chat(array $messages, int $maxTokens = 4000, float $temperature = 0.2): array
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
                ],
                'json' => [
                    'model' => $this->mistralModel,
                    'messages' => $messages,
                    'max_tokens' => $maxTokens,
                    'temperature' => $temperature,
                    'stream' => false,
                ],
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
            $data = $response->toArray();
        } catch (MistralApiException $e) {
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw new MistralApiException(MistralApiException::REASON_ERROR, 'API Mistral injoignable.', $e);
        } catch (ExceptionInterface $e) {
            throw new MistralApiException(MistralApiException::REASON_ERROR, 'Réponse invalide de l’API Mistral.', $e);
        }

        $content = $this->extractText($data['choices'][0]['message']['content'] ?? null);
        if ($content === null) {
            throw new MistralApiException(MistralApiException::REASON_ERROR, 'Le modèle Mistral a renvoyé une réponse vide.');
        }
        $usage = $data['usage'] ?? [];

        return [
            'content' => $content,
            'usage' => [
                'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            ],
        ];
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
