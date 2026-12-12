<?php

namespace App\Tests\Service\Chat;

use App\Repository\KeyValueRepository;
use App\Service\Chat\ChatAdminService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Couverture de ChatAdminService::fetchContext() (GET /context, lecture seule).
 * Le middleware est simulé avec MockHttpClient ; aucun appel réseau réel.
 */
final class ChatAdminServiceFetchContextTest extends TestCase
{
    public function testReponse200ValideRetourneLeTableauNormalise(): void
    {
        $client = $this->service(new MockHttpClient(static function (string $method, string $url): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('http://127.0.0.1:8090/context', $url);

            return new MockResponse(json_encode([
                'enabled' => true,
                'valid' => false,
                'version' => 'v3',
                'sha256' => 'abc123def',
                'tokens' => 512,
                'max_tokens' => 4096,
                'size' => 2048,
                'updated_at' => '2026-01-15T10:00:00+00:00',
                'body' => 'Tu es un assistant.',
            ]));
        }));

        $contexte = $client->fetchContext();

        self::assertNotNull($contexte);
        self::assertSame(
            [
                'enabled' => true,
                'valid' => false,
                'version' => 'v3',
                'sha256' => 'abc123def',
                'tokens' => 512,
                'max_tokens' => 4096,
                'size' => 2048,
                'updated_at' => '2026-01-15T10:00:00+00:00',
                'body' => 'Tu es un assistant.',
            ],
            $contexte,
        );
        // Types stricts : entiers (pas de chaînes numériques) pour les compteurs.
        self::assertIsInt($contexte['tokens']);
        self::assertIsInt($contexte['max_tokens']);
        self::assertIsInt($contexte['size']);
        self::assertIsBool($contexte['enabled']);
        self::assertIsBool($contexte['valid']);
    }

    public function testChampOptionnelAbsentOuDeTypeInattenduValeursDeRepli(): void
    {
        // tokens en chaîne, body absent, sha256 numérique, version absente.
        $client = $this->service(new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'enabled' => true,
            'valid' => true,
            'sha256' => 12345,
            'tokens' => '512',
            'updated_at' => 42,
        ]))));

        $contexte = $client->fetchContext();

        self::assertNotNull($contexte, 'Un champ optionnel mal typé ne doit pas invalider la réponse.');
        self::assertTrue($contexte['enabled']);
        self::assertTrue($contexte['valid']);
        self::assertNull($contexte['version']);
        self::assertNull($contexte['sha256']);
        self::assertSame(0, $contexte['tokens']);
        self::assertSame(0, $contexte['max_tokens']);
        self::assertSame(0, $contexte['size']);
        self::assertNull($contexte['updated_at']);
        self::assertNull($contexte['body']);
    }

    public function testBooleenEnabledAbsentRetourneNull(): void
    {
        $client = $this->service(new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'valid' => true,
            'tokens' => 10,
        ]))));
        self::assertNull($client->fetchContext());
    }

    public function testBooleenValidDeTypeInattenduRetourneNull(): void
    {
        $client = $this->service(new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'enabled' => true,
            'valid' => 'oui',
        ]))));
        self::assertNull($client->fetchContext());
    }

    public function testStatutHttpNon200RetourneNull(): void
    {
        $client = $this->service(new MockHttpClient(static fn (): MockResponse => new MockResponse('{"detail":"boom"}', ['http_code' => 503])));
        self::assertNull($client->fetchContext());
    }

    public function testTransportExceptionRetourneNull(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->method('request')->willThrowException(new \Symfony\Component\HttpClient\Exception\TransportException('Connexion refusée'));

        $client = $this->serviceWithClient($http);
        self::assertNull($client->fetchContext(), 'Un middleware injoignable doit donner un affichage dégradé (null), pas d\'exception.');
    }

    public function testEnvoiDeLEnteteAuthorizationBearer(): void
    {
        $client = $this->service(new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            $headers = json_encode($options['headers'] ?? []);
            self::assertStringContainsString('Bearer jeton-secret', $headers);

            return new MockResponse(json_encode(['enabled' => true, 'valid' => true]));
        }), 'jeton-secret');

        self::assertNotNull($client->fetchContext());
    }

    /**
     * Fabrique le service avec un client HTTP simulé ; le dépôt KeyValue n'est
     * jamais touché par fetchContext (pas d'appel vers le middleware en écriture).
     */
    private function service(MockHttpClient $httpClient, string $token = 'secret-token'): ChatAdminService
    {
        return new ChatAdminService(
            $httpClient,
            'http://127.0.0.1:8090',
            $token,
            $this->createMock(KeyValueRepository::class),
        );
    }

    private function serviceWithClient(HttpClientInterface $httpClient): ChatAdminService
    {
        return new ChatAdminService(
            $httpClient,
            'http://127.0.0.1:8090',
            'secret-token',
            $this->createMock(KeyValueRepository::class),
        );
    }
}
