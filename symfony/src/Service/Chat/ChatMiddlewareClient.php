<?php

namespace App\Service\Chat;

use App\Exception\ChatMiddlewareException;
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
    private const TIMEOUT_SECONDS = 300;

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $researchMiddlewareUrl,
        private string $researchMiddlewareToken,
    ) {
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     * @return string contenu textuel de la réponse
     * @throws ChatMiddlewareException sur 409 (occupé), 503 (indisponible) ou réponse invalide
     */
    public function chat(array $messages, int $maxTokens = 2000, float $temperature = 0.3): string
    {
        $url = rtrim($this->researchMiddlewareUrl, '/').'/v1/chat/completions';
        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->researchMiddlewareToken,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'model' => 'local',
                    'messages' => $messages,
                    'max_tokens' => $maxTokens,
                    'temperature' => $temperature,
                    'stream' => false,
                ],
                'timeout' => self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            if ($status === 409) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_BUSY, 'Une génération est déjà en cours sur le modèle local.');
            }
            if ($status === 503) {
                throw new ChatMiddlewareException(ChatMiddlewareException::REASON_UNAVAILABLE, 'Le backend LLM local est indisponible.');
            }
            $data = $response->toArray();
        } catch (ChatMiddlewareException $e) {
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
}
