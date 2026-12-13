<?php

namespace App\Service\Distill;

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lecture du bloc de contexte actuellement injecté par le research-middleware
 * (GET /context, lecture seule), pour que la condensation nocturne parte du
 * bloc en service au lieu de le reconstruire depuis zéro.
 *
 * Même route et même jeton que la page d'admin du chat ; un état dégradé
 * (middleware injoignable, bloc désactivé ou invalide, corps vide) renvoie
 * null : l'appelant doit alors refuser d'écrire un brouillon, jamais produire
 * un bloc de remplacement qui écraserait celui de l'owner.
 */
final readonly class InstalledContextReader
{
    private const TIMEOUT_SECONDS = 10;

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $researchMiddlewareUrl,
        private string $researchMiddlewareToken,
    ) {
    }

    /**
     * @return array{body: string, sha256: string|null, tokens: int}|null
     */
    public function fetch(): ?array
    {
        try {
            $response = $this->httpClient->request('GET', rtrim($this->researchMiddlewareUrl, '/').'/context', [
                'headers' => ['Authorization' => 'Bearer '.$this->researchMiddlewareToken],
                'timeout' => self::TIMEOUT_SECONDS,
            ]);
            if ($response->getStatusCode() !== 200) {
                return null;
            }
            $data = $response->toArray();
        } catch (ExceptionInterface|TransportException) {
            return null;
        }

        $body = $data['body'] ?? null;
        if (($data['enabled'] ?? null) !== true || ($data['valid'] ?? null) !== true || !is_string($body) || trim($body) === '') {
            return null;
        }

        return [
            'body' => $body,
            'sha256' => is_string($data['sha256'] ?? null) ? $data['sha256'] : null,
            'tokens' => is_int($data['tokens'] ?? null) ? $data['tokens'] : 0,
        ];
    }
}
